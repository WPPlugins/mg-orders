<?php
if(!defined('ABSPATH'))exit;

/**
 * MG OMS Center 1.4.0: konta pracowników, logowanie, ustawienia konta, pakowanie i ekrany startowe dla MG OMS Desktop 0.7.
 *
 * Zlecenie MENADŻERA 28.11.2026 (decyzje.md 27.11.2026: „konta zaplanuj na 0.7”, „oraz predefiniowane ustawienia na 0.7”, „Po Desktop 0.6”).
 * Plan: mg-oms-desktop/README.md („Plan 0.7”, „Zmiany zbierane do 0.7”) i plan-v1.md rozdz. 2.1, 3, 4. Umowa tras: mobile-api.json.
 * Zasady:
 * - Ta sama przestrzeń `mgoms-mobile/v1` i ten sam klucz komputera (X-MGOMS-Key, urządzenie 'rodzaj' => 'komputer'): bramka, limit prób,
 *   brak pamięci podręcznej i brak CORS z mobile.php. Telefon nie widzi tras tej części (404).
 * - Konto = użytkownik WordPressa. Nowe konto dostaje rolę „MG Pracownik” bez uprawnień: nie loguje się do kokpitu, przez XML-RPC
 *   ani hasłami aplikacji (blokada w center.php). Istniejące konto (np. właściciela) też może być kontem aplikacji, wtedy działa sufit
 *   jego prawdziwych uprawnień. Hasło do aplikacji osobne (skrót wp_hash_password w mecie łącznika), nie hasło WordPressa.
 * - Sesja `mgs1_<id>_<sekret>` w nagłówku X-MGOMS-Session, w bazie tylko skrót SHA-256; jedna na komputer; wygasa po bezczynności
 *   (ustawienie, domyślnie 30 min) i po 12 h; zmiana profilu, hasła, komputerów albo wyłączenie konta kasuje ją od razu.
 * - Logowanie: ten sam błąd dla złej nazwy i złego hasła; 5 błędnych haseł konta na komputerze = blokada konta na tym komputerze na 15 min
 *   (licznik na konto, nie na adres); 30 błędnych prób na komputer (wszystkie nazwy razem) na 15 min; od 1.6.10 także 15 błędnych prób
 *   konta na wszystkich komputerach razem = blokada konta wszędzie na 15 min (zdejmuje ją nowe hasło od administratora).
 *   Każda blokada konta w dzienniku.
 * - Prawo działa tylko wtedy, gdy ma je profil konta, pozwala na nie zakres komputera i (dla istniejącego konta WordPressa) jego uprawnienia.
 * - Pierwszy zapis z aplikacji: tylko pakowanie (MG Zamówienia, klucz `desktop` → `pakowanie`), przy uprawnieniu komputera „pakowanie”
 *   (domyślnie wyłączone) i prawie profilu `pakowanie`. Zapis tylko POST z nagłówkiem Idempotency-Key; dane wychodzą wybranymi polami, bez HTML.
 */
final class MGOMS_Orders_Api_Desktop {
    const ROLE='mgoms_pracownik';
    const META='_mgoms_center_desktop';
    const OPT_SET='mgoms_center_desktop_ustawienia';
    const OPT_PROFILES='mgoms_center_desktop_profile';
    const OPT_SESSIONS='mgoms_center_desktop_sesje';
    const OPT_LOG='mgoms_center_desktop_dziennik';
    const OPT_ROLLOUT='mgoms_center_desktop_rozeslanie';
    /** Ustawienia konta i ostatnie logowanie osobno od zapisu administratora (aplikacja nigdy nie nadpisze profilu, hasła ani wyłączenia). */
    const META_UST='_mgoms_center_desktop_ust';
    const META_OST='_mgoms_center_desktop_ost';
    /** Karta pracownika z PIN-em (decyzja właściciela 28.11.2026, prośba czatu MG OMS Desktop): skrót PIN-u osobno, ustawia go pracownik w aplikacji. */
    const META_PIN='_mgoms_center_desktop_pin';
    /** Kod Code 128 (zestaw B): szerokości pasków i odstępów wartości 0–106 (ten sam standard co karty poleceń MG Zamówień, własna kopia). */
    const C128=['212222','222122','222221','121223','121322','131222','122213','122312','132212','221213','221312','231212','112232','122132','122231','113222','123122','123221','223211','221132','221231','213212','223112','312131','311222','321122','321221','312212','322112','322211','212123','212321','232121','111323','131123','131321','112313','132113','132311','211313','231113','231311','112133','112331','132131','113123','113321','133121','313121','211331','231131','213113','213311','213131','311123','311321','331121','312113','312311','332111','314111','221411','431111','111224','111422','121124','121421','141122','141221','112214','112412','122114','122411','142112','142211','241211','221114','413111','241112','134111','111242','121142','121241','114212','124112','124211','411212','421112','421211','212141','214121','412121','111143','111341','131141','114113','114311','411113','411311','113141','114131','311141','411131','211412','211214','211232'];
    /** Logowania (udane, błędne, blokady) osobno od zmian kont: błędne próby nie wypychają wpisów administratora. */
    const OPT_LOG_IN='mgoms_center_desktop_logowania';
    /** 1.5.0: zmiany z aplikacji przez zadania modułów (kto, zadanie, komputer); szczegóły w dzienniku modułu. */
    const OPT_LOG_OPS='mgoms_center_desktop_zmiany';
    /** Liczniki prób logowania (zapis porównaj-i-zamień, więc równoległe próby się nie gubią). */
    const OPT_TRIES='mgoms_center_desktop_proby';
    /** Limit błędnych prób na komputer (wszystkie nazwy razem) w 15 minut. */
    const DEVICE_FAILS=30;
    /** Stany, których pakowanie z aplikacji nie ustawia (anulowanie, zwrot, płatność i szkice zostają w panelu). */
    const NO_PACK_STATUS=['cancelled','refunded','failed','pending','checkout-draft','trash'];
    const MAX_ACCOUNTS=200;
    /** Sesja wygasa najpóźniej po 12 h od zalogowania. */
    const TTL=43200;
    const IDLE=[15,30,60,120,240];
    const FAILS=5;
    /** 1.6.10: limit błędnych prób na konto na wszystkich komputerach razem (hasło i karta) w oknie BLOCK. */
    const ACCOUNT_FAILS=15;
    /** 1.6.11: po tylu błędnych PIN-ach z rzędu (bez okna czasu, licznik do udanego logowania) PIN karty jest wyłączany; hasło działa dalej. */
    const PIN_FAILS=10;
    /** 1.6.11: liczniki błędnych PIN-ów [numer użytkownika => liczba], zapis porównaj-i-zamień, bez autoload. */
    const OPT_PIN_FAILS='mgoms_center_desktop_pin_bledy';
    const BLOCK=900;
    /** 1.4.1 (właściciel 28.11.2026, Desktop 0.8): czwarty profil „E-commerce” (oferty, Allegro, import, ceny; bez pakowania). */
    const PROFILES=['administrator'=>'Administrator','kierownik'=>'Manager','magazynier'=>'Warehouse worker','ecommerce'=>'E-commerce'];
    /** Prawa profilu (0.7); identyfikatory jak przełączniki zakresu urządzenia, plus pulpit, pakowanie i zespół. */
    const RIGHTS=[
        'zamowienia'=>'Orders (list and order details)','kwoty'=>'Amounts (sales, prices, order values)','dane_kupujacych'=>'Buyer name and city',
        'dane_wysylki'=>'Shipping data: delivery address, phone, buyer note and order notes (only on a computer with this permission)',
        'statystyki'=>'Sales statistics and charts','produkty'=>'Products and scanner','kompletacja'=>'Pick list','stan'=>'Store status (technical)',
        'pulpit'=>'Module cards on the dashboard','zespol'=>'Team results: who packed how much, who is packing now',
        'dziennik_zespolu'=>'Work log of the team (without it: only own entries)',
        'aktywnosc_zespolu'=>'Activity of employees: logins, time in the app (only profiles based on Administrator)',
        'pakowanie'=>'Packing (start, stop and finish packing)','przejmowanie'=>'Taking over packing: stop or take over the packing of another person',
        'zamowienia_zmiana'=>'Order changes: status, flags, note, tracking number','produkty_zmiana'=>'Product changes: data, attributes, stock',
        'ceny'=>'Prices and promotions','oferty'=>'Offers on sales channels (e.g. Allegro)','tresci'=>'Content: blog, banners, social media posts',
    ];
    /**
     * 1.5.0: prawa zapisu (czerwona belka w pulpicie). Pakowanie i przejmowanie idą trasami /pakowanie; pozostałe przez zadania modułów (/zadania),
     * tylko na komputerze z uprawnieniem „zapis” (domyślnie wyłączone). Reszta RIGHTS to odczyt (niebieska belka).
     */
    const WRITE=['pakowanie','przejmowanie','zamowienia_zmiana','produkty_zmiana','ceny','oferty','tresci'];
    /** Uprawnienia WordPressa, które łącznik może dać kontu „MG Pracownik” na czas zadania (pole `uprawnienie`); nigdy manage_options. */
    const TASK_CAPS=['edit_shop_orders','edit_products','manage_woocommerce','edit_posts','publish_posts','edit_pages','upload_files','view_woocommerce_reports','manage_product_terms'];
    const DEFAULT_RIGHTS=[
        'administrator'=>['zamowienia','kwoty','dane_kupujacych','dane_wysylki','statystyki','produkty','kompletacja','stan','pulpit','zespol','dziennik_zespolu','aktywnosc_zespolu','pakowanie','przejmowanie','zamowienia_zmiana','produkty_zmiana','ceny','oferty','tresci'],
        'kierownik'=>['zamowienia','dane_kupujacych','dane_wysylki','produkty','kompletacja','zespol','dziennik_zespolu','pakowanie','przejmowanie','produkty_zmiana'],
        'magazynier'=>['zamowienia','dane_wysylki','produkty','kompletacja','pakowanie'],
        'ecommerce'=>['zamowienia','kwoty','statystyki','produkty','stan','pulpit','produkty_zmiana','ceny','oferty','tresci'],
    ];
    /** Ekran po zalogowaniu. */
    const STARTS=['pulpit'=>'Dashboard','panel'=>'Manager panel','panel_ecommerce'=>'E-commerce panel','moja_praca'=>'My work','pakowanie'=>'Packing','zamowienia'=>'Orders'];
    /** Gotowe zestawy ustawień konta dla profili („Ustawienia domyślne profilu”, administrator zmienia je w pulpicie). */
    const PRESETS=[
        'administrator'=>['start'=>'pulpit','tekst'=>100,'kontrast'=>false,'mniej_animacji'=>false,'lektor'=>false,'dzwieki'=>true,'motyw'=>'system'],
        'kierownik'=>['start'=>'panel','tekst'=>100,'kontrast'=>false,'mniej_animacji'=>false,'lektor'=>false,'dzwieki'=>true,'motyw'=>'system'],
        'magazynier'=>['start'=>'pakowanie','tekst'=>120,'kontrast'=>false,'mniej_animacji'=>false,'lektor'=>false,'dzwieki'=>true,'motyw'=>'system'],
        'ecommerce'=>['start'=>'panel_ecommerce','tekst'=>100,'kontrast'=>false,'mniej_animacji'=>false,'lektor'=>false,'dzwieki'=>true,'motyw'=>'system'],
    ];
    const BOOLS=['kontrast','mniej_animacji','lektor','dzwieki'];
    /** Motywy aplikacji (1.6.1, właściciel 28.11.2026: każdy pracownik ustawia własny, zapis przy koncie). Inna wartość = motyw bez zmian. */
    const THEMES=['system','jasny','ciemny','dark','czerwony','cieply','neutralny','zimny','wiosenny'];
    /** Forma zwracania się do pracownika (1.6.1): pusta = neutralnie (domyślnie). Nie ma jej w zestawach profili: rozesłanie i „Przywróć ustawienia profilu” jej nie zmieniają. */
    const FORMS=['','on','ona'];
    /** Trasy: [metoda, funkcja, sesja wymagana]. */
    const ROUTES=[
        '/konto/logowanie'=>[['GET','login_list',false],['POST','login',false]],
        '/konto/wyloguj'=>[['POST','logout',true]],
        '/konto'=>[['GET','me',true]],
        '/konto/ustawienia'=>[['GET','settings_get',true],['POST','settings_set',true]],
        '/konto/ustawienia/przywroc'=>[['POST','settings_reset',true]],
        '/konto/pin'=>[['POST','pin_set',true]],
        '/konto/sprawdz'=>[['POST','check',false]],
        '/pakowanie/kolejka'=>[['GET','p_queue',true]],
        '/pakowanie/nastepne'=>[['POST','p_next',true]],
        '/pakowanie/zamowienie/(?P<id>\d{1,12})'=>[['GET','p_order',true]],
        '/pakowanie/znajdz'=>[['GET','p_find',true]],
        '/pakowanie/zacznij'=>[['POST','p_start',true]],
        '/pakowanie/dotknij'=>[['POST','p_touch',true]],
        '/pakowanie/przerwij'=>[['POST','p_stop',true]],
        '/pakowanie/zakoncz'=>[['POST','p_done',true]],
        '/pakowanie/statusy'=>[['GET','p_statuses',true]],
        '/pakowanie/dzien'=>[['GET','p_day',true]],
        '/panel'=>[['GET','panel',true]],
        '/moja-praca'=>[['GET','my_work',true]],
        '/zadania'=>[['GET','tasks_list',true]],
        '/dziennik-pracy'=>[['GET','worklog',true]],
        '/konto/aktywnosc'=>[['POST','activity_ping',true]],
        '/aktywnosc'=>[['GET','activity',true]],
        '/zadania/(?P<id>[a-z0-9-]{1,40}\.[a-z0-9_]{1,60})'=>[['POST','task_run',true]],
        '/pakowanie/etykieta/(?P<id>\d{1,12})'=>[['GET','p_label',true]],
        '/karta-pracownika'=>[['GET','employee_card',true]],
    ];
    /** Teksty: źródło angielskie => [polski, niemiecki]; brak = tekst z mobile.php albo angielski. */
    const TR=[
        // 1.7.0
        'Accounts for the MG OMS Desktop app: each has a profile, a password or a card with a PIN, and a list of computers.'=>['Konta do aplikacji MG OMS Desktop: każde ma profil, hasło albo kartę z PIN-em i listę komputerów.','Konten für die App MG OMS Desktop: jedes mit Profil, Passwort oder Karte mit PIN und einer Liste von Computern.'],
        'All'=>['Wszyscy','Alle'],
        'Active'=>['Aktywni','Aktiv'],
        'Working now'=>['Pracują teraz','Arbeiten gerade'],
        'Card without PIN'=>['Karta bez PIN-u','Karte ohne PIN'],
        'Disabled'=>['Wyłączeni','Deaktiviert'],
        'Every profile'=>['Każdy profil','Jedes Profil'],
        'Employee'=>['Pracownik','Person'],
        'Last'=>['Ostatnio','Zuletzt'],
        'card without PIN'=>['karta bez PIN-u','Karte ohne PIN'],
        'now'=>['teraz','jetzt'],
        // 1.6.0: strona „Pracownicy i aplikacje”, kreator, samouczek
        'A new account works only in the MG OMS apps: it cannot enter the WordPress dashboard.'=>['Nowe konto działa tylko w aplikacjach MG OMS: nie wejdzie do kokpitu WordPressa.','Ein neues Konto funktioniert nur in den MG-OMS-Apps: Es kann das WordPress-Dashboard nicht öffnen.'],
        'Add another employee'=>['Dodaj kolejnego','Weitere Person hinzufügen'],
        'Add employee'=>['Dodaj pracownika','Mitarbeiter hinzufügen'],
        'Add the first employee: the wizard takes 5 short steps and prints the card.'=>['Dodaj pierwszego pracownika: kreator ma 5 krótkich kroków i drukuje kartę.','Fügen Sie die erste Person hinzu: Der Assistent hat 5 kurze Schritte und druckt die Karte.'],
        'At least 8 characters'=>['Co najmniej 8 znaków','Mindestens 8 Zeichen'],
        'Back'=>['Wstecz','Zurück'],
        'Cancel'=>['Anuluj','Abbrechen'],
        'Choose the WordPress account.'=>['Wybierz konto WordPressa.','Wählen Sie das WordPress-Konto.'],
        'Copied'=>['Skopiowano','Kopiert'],
        'Copy the password'=>['Kopiuj hasło','Passwort kopieren'],
        'Create your own profile'=>['Utwórz własny profil','Eigenes Profil erstellen'],
        'Done'=>['Gotowe','Fertig'],
        'Everything: sales, amounts, statistics, changes in the store.'=>['Wszystko: sprzedaż, kwoty, statystyki, zmiany w sklepie.','Alles: Verkäufe, Beträge, Statistiken, Änderungen im Shop.'],
        'Fill in the name and the login name (at least 3 characters).'=>['Wpisz imię i nazwę logowania (co najmniej 3 znaki).','Geben Sie den Namen und den Anmeldenamen ein (mindestens 3 Zeichen).'],
        'For example your own account of the owner'=>['Na przykład twoje konto właściciela','Zum Beispiel Ihr eigenes Inhaberkonto'],
        'Generate a password'=>['Wygeneruj hasło','Passwort erzeugen'],
        'Give the password and the card personally. The password is shown only now.'=>['Przekaż hasło i kartę osobiście. Hasło widać tylko teraz.','Übergeben Sie Passwort und Karte persönlich. Das Passwort wird nur jetzt angezeigt.'],
        'Go to the list'=>['Przejdź do listy','Zur Liste'],
        'How will this person log in?'=>['Jak ta osoba będzie się logować?','Wie meldet sich diese Person an?'],
        'I will type it'=>['Wpiszę sam','Ich gebe es selbst ein'],
        'Login with the card and a PIN; the employee sets the PIN after the first login'=>['Logowanie kartą i PIN-em; PIN pracownik ustawia po pierwszym logowaniu','Anmeldung mit Karte und PIN; die PIN legt die Person nach der ersten Anmeldung fest'],
        'Manage'=>['Zarządzaj','Verwalten'],
        'Most often: a person in the warehouse or in sales'=>['Najczęściej: osoba w magazynie albo w sprzedaży','Meistens: eine Person im Lager oder im Verkauf'],
        'Name'=>['Imię i nazwisko','Name'],
        'Next'=>['Dalej','Weiter'],
        'No employee matches the search.'=>['Żaden pracownik nie pasuje do wyszukiwania.','Keine Person passt zur Suche.'],
        'No employees yet.'=>['Nie ma jeszcze pracowników.','Noch keine Mitarbeiter.'],
        'Offers, Allegro, import and prices.'=>['Oferty, Allegro, import i ceny.','Angebote, Allegro, Import und Preise.'],
        'On which computers may this person work?'=>['Na których komputerach ta osoba może pracować?','An welchen Computern darf diese Person arbeiten?'],
        'Own profile, based on %s.'=>['Własny profil, na podstawie: %s.','Eigenes Profil, basierend auf: %s.'],
        'Packing and picking orders, without amounts.'=>['Pakowanie i kompletacja zamówień, bez kwot.','Packen und Kommissionieren von Bestellungen, ohne Beträge.'],
        'Print an employee card'=>['Wydrukuj kartę pracownika','Mitarbeiterkarte drucken'],
        'Profile, computers and state'=>['Profil, komputery i stan','Profil, Computer und Status'],
        'Profiles and rights'=>['Profile i prawa','Profile und Rechte'],
        'Search employee…'=>['Szukaj pracownika…','Person suchen…'],
        'Shown once at the end, to give personally'=>['Pokażemy je raz na końcu, do przekazania osobiście','Wird einmal am Ende angezeigt, zur persönlichen Übergabe'],
        'Step %1$d of %2$d'=>['Krok %1$d z %2$d','Schritt %1$d von %2$d'],
        'Suggested from the name; letters, digits, dot, dash.'=>['Podpowiadana z imienia; litery, cyfry, kropka, myślnik.','Aus dem Namen vorgeschlagen; Buchstaben, Ziffern, Punkt, Bindestrich.'],
        'The account of %s is ready'=>['Konto %s jest gotowe','Das Konto von %s ist bereit'],
        'The app password is separate from the WordPress password.'=>['Hasło do aplikacji jest inne niż hasło do WordPressa.','Das App-Passwort ist vom WordPress-Passwort getrennt.'],
        'The name has to be typed'=>['Nazwę trzeba wpisać','Der Name muss eingegeben werden'],
        'The profile decides what the employee sees in the app and what they may change. You can change it later with one click.'=>['Profil decyduje, co pracownik widzi w aplikacji i co może zmieniać. Zmienisz go później jednym kliknięciem.','Das Profil bestimmt, was die Person in der App sieht und ändern darf. Sie können es später mit einem Klick ändern.'],
        'Usually all. Choose computers when, for example, a warehouse worker should log in only at the packing station.'=>['Zwykle wszystkie. Wybierz komputery, gdy na przykład magazynier ma logować się tylko przy stanowisku pakowania.','Meist alle. Wählen Sie Computer, wenn sich z. B. eine Lagerkraft nur am Packplatz anmelden soll.'],
        'Warehouse manager: team, packing, taking over.'=>['Kierownik magazynu: zespół, pakowanie, przejmowanie.','Lagerleitung: Team, Packen, Übernehmen.'],
        'What work will this person do?'=>['Jaką pracę będzie wykonywać ta osoba?','Welche Arbeit macht diese Person?'],
        'Who is it?'=>['Kto to jest?','Wer ist es?'],
        'Who it is'=>['Kto to','Wer'],
        'WordPress account'=>['konto WordPressa','WordPress-Konto'],
        'activity'=>['aktywność','Aktivität'],
        'all computers, also those added later'=>['wszystkie komputery, także dodane później','alle Computer, auch später hinzugefügte'],
        'amounts'=>['kwoty','Beträge'],
        'buyers'=>['kupujący','Käufer'],
        'card'=>['karta','Karte'],
        'card + PIN'=>['karta + PIN','Karte + PIN'],
        'content'=>['treści','Inhalte'],
        'copy a ready one and adjust the rights'=>['skopiuj gotowy i dopasuj prawa','ein fertiges kopieren und Rechte anpassen'],
        'everything'=>['wszystko','alles'],
        'last login %s'=>['ostatnio %s','zuletzt %s'],
        'modules'=>['moduły','Module'],
        'never logged in'=>['jeszcze się nie logował','noch nie angemeldet'],
        'offers'=>['oferty','Angebote'],
        'order changes'=>['zmiany zamówień','Bestelländerungen'],
        'orders'=>['zamówienia','Bestellungen'],
        'packing'=>['pakowanie','Packen'],
        'pick list'=>['kompletacja','Kommissionierung'],
        'prices'=>['ceny','Preise'],
        'product changes'=>['zmiany produktów','Produktänderungen'],
        'products'=>['produkty','Produkte'],
        'statistics'=>['statystyki','Statistiken'],
        'store status'=>['stan sklepu','Shopstatus'],
        'take over'=>['przejmowanie','Übernehmen'],
        'team'=>['zespół','Team'],
        'work log'=>['dziennik pracy','Arbeitsprotokoll'],
        'Employee accounts'=>['Konta pracowników','Mitarbeiterkonten'],
        'Accounts for the MG OMS Desktop app. Every employee logs in on a connected computer with their own name and app password.'=>['Konta do aplikacji MG OMS Desktop. Każdy pracownik loguje się na połączonym komputerze swoją nazwą i hasłem do aplikacji.','Konten für die App MG OMS Desktop. Jede Person meldet sich auf einem verbundenen Computer mit eigenem Namen und App-Passwort an.'],
        'A new account cannot log in to the WordPress dashboard: it gets the role "MG Employee" without rights. The app password is separate from the WordPress password.'=>['Nowe konto nie loguje się do kokpitu WordPressa: dostaje rolę „MG Pracownik” bez uprawnień. Hasło do aplikacji jest osobne od hasła WordPressa.','Ein neues Konto kann sich nicht im WordPress-Dashboard anmelden: Es erhält die Rolle „MG Mitarbeiter“ ohne Rechte. Das App-Passwort ist vom WordPress-Passwort getrennt.'],
        'MG Employee'=>['MG Pracownik','MG Mitarbeiter'],
        'Administrator'=>['Administrator','Administrator'],
        'Manager'=>['Kierownik','Leitung'],
        'Warehouse worker'=>['Magazynier','Lagerist'],
        'E-commerce'=>['E-commerce','E-Commerce'],
        'E-commerce panel'=>['Panel e-commerce','E-Commerce-Ansicht'],
        'Login'=>['Logowanie','Anmeldung'],
        'List of accounts (tiles with names, then the password)'=>['Lista kont (kafelki z imionami, potem hasło)','Kontenliste (Kacheln mit Namen, dann Passwort)'],
        'Type the name (nobody sees which accounts exist)'=>['Wpisz nazwę (nikt nie widzi, jakie konta istnieją)','Namen eingeben (niemand sieht, welche Konten es gibt)'],
        'Log out after inactivity'=>['Wyloguj po bezczynności','Abmelden nach Inaktivität'],
        '%d min'=>['%d min','%d Min.'],
        'Computers require an employee login'=>['Komputery wymagają logowania pracownika','Computer erfordern eine Mitarbeiteranmeldung'],
        'On: without a logged-in employee a computer sees nothing but the login screen. Off (default, as before 1.4.0): a computer sees what it is allowed to see, and an employee who logs in sees only what their profile allows.'=>['Włączone: bez zalogowanego pracownika komputer widzi tylko ekran logowania. Wyłączone (domyślnie, jak przed 1.4.0): komputer widzi to, na co mu pozwolono, a zalogowany pracownik tylko to, na co pozwala jego profil.','Ein: Ohne angemeldete Person sieht ein Computer nur den Anmeldebildschirm. Aus (Standard, wie vor 1.4.0): Ein Computer sieht, was ihm erlaubt ist, und eine angemeldete Person nur, was ihr Profil erlaubt.'],
        'Accounts exist, but computers do not require a login yet: a computer without a logged-in employee sees everything it is allowed to see.'=>['Konta już są, ale komputery jeszcze nie wymagają logowania: komputer bez zalogowanego pracownika widzi wszystko, na co mu pozwolono.','Konten gibt es schon, aber Computer erfordern noch keine Anmeldung: Ein Computer ohne angemeldete Person sieht alles, was ihm erlaubt ist.'],
        'Save login settings'=>['Zapisz ustawienia logowania','Anmeldeeinstellungen speichern'],
        'No accounts yet.'=>['Nie ma jeszcze kont.','Noch keine Konten.'],
        'Account'=>['Konto','Konto'],
        'Profile'=>['Profil','Profil'],
        'State'=>['Stan','Status'],
        'Last login'=>['Ostatnie logowanie','Letzte Anmeldung'],
        'active'=>['aktywne','aktiv'],
        'disabled'=>['wyłączone','deaktiviert'],
        'hidden on the login list'=>['ukryte na liście logowania','in der Anmeldeliste verborgen'],
        'all computers'=>['wszystkie komputery','alle Computer'],
        'computers: %s'=>['komputery: %s','Computer: %s'],
        'no computer'=>['żaden komputer','kein Computer'],
        'never'=>['nigdy','nie'],
        'existing WordPress account (%s)'=>['istniejące konto WordPressa (%s)','bestehendes WordPress-Konto (%s)'],
        'Change'=>['Zmień','Ändern'],
        'Hide on the login list'=>['Ukryj na liście logowania','In der Anmeldeliste verbergen'],
        'Disable the account (the employee cannot log in, nothing is deleted)'=>['Wyłącz konto (pracownik nie zaloguje się, nic nie jest usuwane)','Konto deaktivieren (keine Anmeldung möglich, nichts wird gelöscht)'],
        'Computers this account may use'=>['Komputery, na których konto może pracować','Computer, die dieses Konto nutzen darf'],
        'All computers, also those added later'=>['Wszystkie komputery, także dodane później','Alle Computer, auch später hinzugefügte'],
        'Only the selected computers'=>['Tylko zaznaczone komputery','Nur die ausgewählten Computer'],
        'New app password'=>['Nowe hasło do aplikacji','Neues App-Passwort'],
        'Leave empty to generate a password.'=>['Zostaw puste, a hasło powstanie samo.','Leer lassen, um ein Passwort zu erzeugen.'],
        'Set password'=>['Ustaw hasło','Passwort setzen'],
        'Remove from the app'=>['Usuń z aplikacji','Aus der App entfernen'],
        'The account can no longer log in to the app and its sessions end. The WordPress user stays (delete it in Users if needed).'=>['Konto nie zaloguje się już do aplikacji, a jego sesje się kończą. Użytkownik WordPressa zostaje (w razie potrzeby usuń go w Użytkownikach).','Das Konto kann sich nicht mehr in der App anmelden, seine Sitzungen enden. Der WordPress-Benutzer bleibt (bei Bedarf unter Benutzer löschen).'],
        'Yes, remove from the app'=>['Tak, usuń z aplikacji','Ja, aus der App entfernen'],
        'Add account'=>['Dodaj konto','Konto hinzufügen'],
        'New employee'=>['Nowy pracownik','Neue Person'],
        'Existing WordPress account'=>['Istniejące konto WordPressa','Bestehendes WordPress-Konto'],
        'Name shown in the app'=>['Imię widoczne w aplikacji','In der App angezeigter Name'],
        'Login name'=>['Nazwa logowania','Anmeldename'],
        'E-mail (optional)'=>['Email (opcjonalnie)','E-Mail (optional)'],
        'App password'=>['Hasło do aplikacji','App-Passwort'],
        'Choose…'=>['Wybierz…','Auswählen…'],
        'Create account'=>['Utwórz konto','Konto erstellen'],
        'Password of %s for the app:'=>['Hasło %s do aplikacji:','App-Passwort von %s:'],
        'Shown only once. Give it to the employee personally.'=>['Pokazane tylko raz. Przekaż je pracownikowi osobiście.','Wird nur einmal angezeigt. Persönlich übergeben.'],
        'Profiles: rights'=>['Profile: prawa','Profile: Rechte'],
        'A right works only when the profile has it, the computer is allowed to see it and, for an existing WordPress account, the account has the WordPress rights for it.'=>['Prawo działa tylko wtedy, gdy ma je profil, komputer może to widzieć, a istniejące konto WordPressa ma do tego uprawnienia WordPressa.','Ein Recht wirkt nur, wenn das Profil es hat, der Computer es sehen darf und ein bestehendes WordPress-Konto die WordPress-Rechte dafür hat.'],
        'Save rights'=>['Zapisz prawa','Rechte speichern'],
        'Default settings of the profile'=>['Ustawienia domyślne profilu','Standardeinstellungen des Profils'],
        'A new account gets these settings. Every employee changes their own in the app; "Restore profile settings" returns to these.'=>['Nowe konto dostaje te ustawienia. Każdy pracownik zmienia swoje w aplikacji; „Przywróć ustawienia profilu” wraca do tych.','Ein neues Konto erhält diese Einstellungen. Jede Person ändert ihre eigenen in der App; „Profileinstellungen wiederherstellen“ kehrt hierher zurück.'],
        'Screen after login'=>['Ekran po zalogowaniu','Bildschirm nach der Anmeldung'],
        'Text size'=>['Wielkość tekstu','Textgröße'],
        'High contrast'=>['Wysoki kontrast','Hoher Kontrast'],
        'Fewer animations'=>['Mniej animacji','Weniger Animationen'],
        'Screen reader voice (reads messages aloud)'=>['Lektor (czyta komunikaty na głos)','Vorlesestimme (liest Meldungen vor)'],
        'Sounds'=>['Dźwięki','Töne'],
        'Save the profile settings'=>['Zapisz ustawienia profilu','Profileinstellungen speichern'],
        'Send to the accounts of this profile'=>['Roześlij do kont tego profilu','An die Konten dieses Profils senden'],
        'Preview'=>['Podgląd','Vorschau'],
        'These accounts get the default settings of the profile %s (their own settings are replaced, the menu and notifications they set stay):'=>['Te konta dostaną ustawienia domyślne profilu %s (ich własne ustawienia zostaną zastąpione; menu i powiadomienia, które sobie ustawili, zostają):','Diese Konten erhalten die Standardeinstellungen des Profils %s (eigene Einstellungen werden ersetzt; selbst eingestelltes Menü und Benachrichtigungen bleiben):'],
        'No accounts with this profile.'=>['Nie ma kont z tym profilem.','Keine Konten mit diesem Profil.'],
        'You can undo it afterwards ("Undo the last sending").'=>['Można to potem cofnąć („Cofnij ostatnie rozesłanie”).','Kann danach rückgängig gemacht werden („Letztes Senden rückgängig“).'],
        'Yes, send'=>['Tak, roześlij','Ja, senden'],
        'Undo the last sending'=>['Cofnij ostatnie rozesłanie','Letztes Senden rückgängig'],
        'Last sending: profile %1$s, %2$s, accounts: %3$d.'=>['Ostatnie rozesłanie: profil %1$s, %2$s, konta: %3$d.','Letztes Senden: Profil %1$s, %2$s, Konten: %3$d.'],
        'Accounts that changed their settings since then are left as they are.'=>['Konta, które od tego czasu zmieniły ustawienia, zostają bez zmian.','Konten, die ihre Einstellungen seitdem geändert haben, bleiben unverändert.'],
        'Log of accounts and logins'=>['Dziennik kont i logowań','Protokoll der Konten und Anmeldungen'],
        'Only an administrator can manage employee accounts.'=>['Kontami pracowników zarządza tylko administrator.','Nur ein Administrator verwaltet Mitarbeiterkonten.'],
        'Saved.'=>['Zapisano.','Gespeichert.'],
        'Could not save. Try again.'=>['Nie udało się zapisać. Spróbuj ponownie.','Speichern fehlgeschlagen. Bitte erneut versuchen.'],
        'Enter the name shown in the app.'=>['Wpisz imię widoczne w aplikacji.','Namen für die App eingeben.'],
        'Login names: letters, digits, dot, dash and underscore, 3 to 60 characters.'=>['Nazwa logowania: litery, cyfry, kropka, myślnik i podkreślenie, od 3 do 60 znaków.','Anmeldename: Buchstaben, Ziffern, Punkt, Binde- und Unterstrich, 3 bis 60 Zeichen.'],
        'This login name or e-mail is already used.'=>['Ta nazwa logowania albo email jest już zajęta.','Dieser Anmeldename oder diese E-Mail ist bereits vergeben.'],
        'The password must have 8 to 128 characters.'=>['Hasło musi mieć od 8 do 128 znaków.','Das Passwort muss 8 bis 128 Zeichen haben.'],
        'Choose a profile.'=>['Wybierz profil.','Profil auswählen.'],
        'Choose an account.'=>['Wybierz konto.','Konto auswählen.'],
        'This account is already in the app.'=>['To konto już jest w aplikacji.','Dieses Konto ist bereits in der App.'],
        'Too many accounts.'=>['Za dużo kont.','Zu viele Konten.'],
        'This account no longer exists.'=>['To konto już nie istnieje.','Dieses Konto existiert nicht mehr.'],
        'The preview has expired or the settings changed. Open the preview again.'=>['Podgląd wygasł albo ustawienia się zmieniły. Otwórz podgląd ponownie.','Die Vorschau ist abgelaufen oder die Einstellungen haben sich geändert. Vorschau erneut öffnen.'],
        'Nothing to undo.'=>['Nie ma czego cofnąć.','Nichts rückgängig zu machen.'],
        'Undone for %d accounts.'=>['Cofnięto dla kont: %d.','Für %d Konten rückgängig gemacht.'],
        'Sent to %d accounts.'=>['Rozesłano do kont: %d.','An %d Konten gesendet.'],
        'Packing from this computer (start, stop and finish packing; the first change of store data from the app)'=>['Pakowanie z tego komputera (zacznij, przerwij i zakończ pakowanie; pierwsza zmiana danych sklepu z aplikacji)','Verpacken an diesem Computer (Verpacken beginnen, abbrechen und abschließen; die erste Änderung von Shopdaten aus der App)'],
        'Off by default. Works only for a logged-in employee whose profile has the right "Packing" and only with MG Orders.'=>['Domyślnie wyłączone. Działa tylko dla zalogowanego pracownika z prawem „Pakowanie” w profilu i tylko z MG Zamówienia.','Standardmäßig aus. Wirkt nur für eine angemeldete Person mit dem Recht „Verpacken“ im Profil und nur mit MG Orders.'],
        'packing allowed'=>['pakowanie dozwolone','Verpacken erlaubt'],
        'system'=>['system','System'],
        'app'=>['aplikacja','App'],
        'user no. %d (deleted)'=>['użytkownik nr %d (usunięty)','Benutzer Nr. %d (gelöscht)'],
        'account added'=>['dodano konto','Konto hinzugefügt'],
        'account changed'=>['zmieniono konto','Konto geändert'],
        'app password changed'=>['zmieniono hasło do aplikacji','App-Passwort geändert'],
        'removed from the app'=>['usunięto z aplikacji','aus der App entfernt'],
        'logged in'=>['zalogowano','angemeldet'],
        'wrong password'=>['błędne hasło','falsches Passwort'],
        'blocked for 15 minutes after 5 wrong passwords'=>['zablokowano na 15 minut po 5 błędnych hasłach','nach 5 falschen Passwörtern für 15 Minuten gesperrt'],
        'card PIN switched off after 10 wrong PINs in a row'=>['wyłączono PIN karty po 10 błędnych PIN-ach z rzędu','Karten-PIN nach 10 falschen PINs in Folge deaktiviert'],
        'blocked on all computers for 15 minutes after 15 wrong attempts'=>['zablokowano na wszystkich komputerach na 15 minut po 15 błędnych próbach','nach 15 Fehlversuchen auf allen Computern für 15 Minuten gesperrt'],
        'logged out'=>['wylogowano','abgemeldet'],
        'login settings changed'=>['zmieniono ustawienia logowania','Anmeldeeinstellungen geändert'],
        'profile rights changed'=>['zmieniono prawa profilu','Profilrechte geändert'],
        'default settings of the profile changed'=>['zmieniono ustawienia domyślne profilu','Standardeinstellungen des Profils geändert'],
        'default settings sent to the accounts'=>['rozesłano ustawienia domyślne do kont','Standardeinstellungen an Konten gesendet'],
        'sending undone'=>['cofnięto rozesłanie','Senden rückgängig gemacht'],
        'the WordPress user was deleted'=>['usunięto użytkownika WordPressa','WordPress-Benutzer gelöscht'],
        'Dashboard'=>['Pulpit','Dashboard'],
        'Manager panel'=>['Panel kierownika','Leitungsansicht'],
        'My work'=>['Moja praca','Meine Arbeit'],
        'Packing'=>['Pakowanie','Verpacken'],
        'Orders (list and order details)'=>['Zamówienia (lista i szczegóły)','Bestellungen (Liste und Details)'],
        'Buyer name and city'=>['Imię i miasto kupującego','Name und Ort der Käufer'],
        'Shipping data: delivery address, phone, buyer note and order notes (only on a computer with this permission)'=>['Dane do wysyłki: adres dostawy, telefon, uwaga kupującego i notatki zamówienia (tylko na komputerze z tym uprawnieniem)','Versanddaten: Lieferadresse, Telefon, Käuferhinweis und Bestellnotizen (nur an einem Computer mit dieser Berechtigung)'],
        'shipping data'=>['dane do wysyłki','Versanddaten'],
        'Computers with the permission "Shipping data" (set by the store owner, only for packing) also show the employee the delivery address, the phone, the note of the buyer and the notes of the order; phones never.'=>['Komputery z uprawnieniem „Dane do wysyłki” (włącza je właściciel sklepu, tylko do pakowania) pokazują pracownikowi także adres dostawy, telefon, uwagę kupującego i notatki zamówienia; telefony nigdy.','Computer mit der Berechtigung „Versanddaten“ (vom Shopinhaber eingeschaltet, nur zum Verpacken) zeigen der Person auch Lieferadresse, Telefon, Käuferhinweis und Bestellnotizen; Telefone nie.'],
        'Store status (technical)'=>['Stan sklepu (techniczny)','Shopstatus (technisch)'],
        'Module cards on the dashboard'=>['Karty modułów na pulpicie','Modulkarten im Dashboard'],
        'Packing (start, stop and finish packing)'=>['Pakowanie (zacznij, przerwij, zakończ)','Verpacken (beginnen, abbrechen, abschließen)'],
        'Team: packing of everybody, taking over packing'=>['Zespół: pakowanie wszystkich, przejmowanie pakowania','Team: Verpacken aller, Übernahme des Verpackens'],
        'Packing of the whole team'=>['Pakowanie całego zespołu','Verpacken des ganzen Teams'],
        'This order is not waiting to be packed.'=>['To zamówienie nie czeka na spakowanie.','Diese Bestellung wartet nicht auf das Verpacken.'],
        'Start packing this order first.'=>['Najpierw zacznij pakować to zamówienie.','Beginnen Sie zuerst mit dem Verpacken dieser Bestellung.'],
        'Order not found.'=>['Nie znaleziono zamówienia.','Bestellung nicht gefunden.'],
        'Print the card'=>['Drukuj kartę','Karte drucken'],
        'Print a new card'=>['Drukuj nową kartę','Neue Karte drucken'],
        'Revoke the card'=>['Unieważnij kartę','Karte sperren'],
        'Yes, revoke the card'=>['Tak, unieważnij kartę','Ja, Karte sperren'],
        'The card and its PIN stop working immediately. The employee still logs in with the password.'=>['Karta i jej PIN przestają działać od razu. Pracownik nadal loguje się hasłem.','Karte und PIN funktionieren sofort nicht mehr. Die Anmeldung mit Passwort bleibt.'],
        'The card is ready. Print this page (Ctrl+P): only the card is printed. The previous card of this account no longer works. The employee sets the PIN in the app after logging in with the password.'=>['Karta gotowa. Wydrukuj tę stronę (Ctrl+P): wydrukuje się tylko karta. Poprzednia karta tego konta już nie działa. PIN pracownik ustawia w aplikacji po zalogowaniu hasłem.','Die Karte ist fertig. Drucken Sie diese Seite (Strg+P): nur die Karte wird gedruckt. Die vorherige Karte dieses Kontos funktioniert nicht mehr. Die PIN legt die Person in der App nach der Anmeldung mit Passwort fest.'],
        'new employee card printed'=>['wydrukowano nową kartę pracownika','neue Mitarbeiterkarte gedruckt'],
        'employee card revoked'=>['unieważniono kartę pracownika','Mitarbeiterkarte gesperrt'],
        'PIN for the card set in the app'=>['ustawiono PIN do karty w aplikacji','PIN für die Karte in der App festgelegt'],
        'account check: tutorial'=>['sprawdzenie konta: samouczek','Kontoprüfung: Tutorial'],
        'Team results: who packed how much, who is packing now'=>['Wyniki zespołu: kto ile spakował, kto teraz pakuje','Teamergebnisse: wer wie viel verpackt hat, wer gerade verpackt'],
        'Taking over packing: stop or take over the packing of another person'=>['Przejmowanie pakowania: przerwij albo przejmij pakowanie innej osoby','Verpacken übernehmen: das Verpacken einer anderen Person abbrechen oder übernehmen'],
        'Order changes: status, flags, note, tracking number'=>['Zmiany zamówień: stan, flagi, notatka, numer przesyłki','Bestelländerungen: Status, Markierungen, Notiz, Sendungsnummer'],
        'Product changes: data, attributes, stock'=>['Zmiany produktów: dane, atrybuty, stany','Produktänderungen: Daten, Attribute, Bestand'],
        'Prices and promotions'=>['Ceny i promocje','Preise und Aktionen'],
        'Offers on sales channels (e.g. Allegro)'=>['Oferty w kanałach sprzedaży (np. Allegro)','Angebote in Verkaufskanälen (z. B. Allegro)'],
        'Content: blog, banners, social media posts'=>['Treści: blog, banery, posty w mediach społecznościowych','Inhalte: Blog, Banner, Social-Media-Beiträge'],
        'Open the preview again: it expired or the values changed.'=>['Otwórz podgląd ponownie: wygasł albo zmieniły się wartości.','Öffnen Sie die Vorschau erneut: Sie ist abgelaufen oder die Werte haben sich geändert.'],
        'This change cannot be undone.'=>['Tej zmiany nie da się cofnąć.','Diese Änderung kann nicht rückgängig gemacht werden.'],
        'change from the app (module task)'=>['zmiana z aplikacji (zadanie modułu)','Änderung aus der App (Modulaufgabe)'],
        'change from the app undone'=>['cofnięto zmianę z aplikacji','Änderung aus der App rückgängig gemacht'],
        'rights: %d'=>['praw: %d','Rechte: %d'],'Right'=>['Prawo','Recht'],
        'Every change is logged. Packing needs the computer permission "Packing", other changes the computer permission "Changes of store data" (tab Computers). The phone only views.'=>['Każda zmiana trafia do dziennika. Pakowanie wymaga uprawnienia komputera „Pakowanie”, pozostałe zmiany uprawnienia „Zmiany danych sklepu” (zakładka Komputery). Telefon tylko podgląda.','Jede Änderung wird protokolliert. Verpacken braucht die Computer-Berechtigung „Verpacken“, andere Änderungen die Berechtigung „Änderungen von Shopdaten“ (Reiter Computer). Das Handy zeigt nur an.'],
        'View only: nothing in the store changes.'=>['Tylko podgląd: nic w sklepie się nie zmienia.','Nur Ansicht: Im Shop ändert sich nichts.'],
        'Changes work from the next request of the app.'=>['Zmiana działa od następnego zapytania aplikacji.','Die Änderung wirkt ab der nächsten Anfrage der App.'],
        'Profiles'=>['Profile','Profile'],'Based on'=>['Na podstawie','Basiert auf'],'Accounts'=>['Konta','Konten'],'own'=>['własny','eigenes'],'Copy'=>['Kopiuj','Kopieren'],
        'Copy a profile to make your own: your own name, the rights and default settings of the copied profile, which you then change below. At most %d own profiles.'=>['Skopiuj profil, żeby zrobić własny: własna nazwa, prawa i ustawienia domyślne kopiowanego profilu, które potem zmieniasz niżej. Najwyżej %d własnych profili.','Kopieren Sie ein Profil für ein eigenes: eigener Name, Rechte und Standardeinstellungen des kopierten Profils, die Sie unten ändern. Höchstens %d eigene Profile.'],
        'Name of the new profile'=>['Nazwa nowego profilu','Name des neuen Profils'],'%s (copy)'=>['%s (kopia)','%s (Kopie)'],'Create profile'=>['Utwórz profil','Profil erstellen'],'Rename'=>['Zmień nazwę','Umbenennen'],'Delete'=>['Usuń','Löschen'],
        'No account uses this profile. Deleting cannot be undone.'=>['Żadne konto nie ma tego profilu. Usunięcia nie da się cofnąć.','Kein Konto nutzt dieses Profil. Das Löschen kann nicht rückgängig gemacht werden.'],
        'Yes, delete the profile'=>['Tak, usuń profil','Ja, Profil löschen'],
        'These accounts move to the profile %s (their sessions end and they get its default settings):'=>['Te konta przejdą do profilu %s (ich sesje się kończą, dostaną jego ustawienia domyślne):','Diese Konten wechseln zum Profil %s (ihre Sitzungen enden, sie erhalten dessen Standardeinstellungen):'],
        'Yes, move the accounts and delete the profile'=>['Tak, przenieś konta i usuń profil','Ja, Konten verschieben und Profil löschen'],
        'Accounts with this profile: %d. Choose where to move them:'=>['Konta z tym profilem: %d. Wybierz, dokąd je przenieść:','Konten mit diesem Profil: %d. Wählen Sie das Ziel:'],
        'Enter the name of the profile.'=>['Wpisz nazwę profilu.','Namen des Profils eingeben.'],'A profile with this name already exists.'=>['Profil o tej nazwie już jest.','Ein Profil mit diesem Namen gibt es schon.'],
        'Too many own profiles.'=>['Za dużo własnych profili.','Zu viele eigene Profile.'],'Only own profiles can be renamed or deleted.'=>['Zmienić nazwę i usunąć można tylko własny profil.','Nur eigene Profile können umbenannt oder gelöscht werden.'],
        'Choose the profile for the accounts.'=>['Wybierz profil dla kont.','Profil für die Konten auswählen.'],
        'own profile created'=>['utworzono własny profil','eigenes Profil erstellt'],'own profile renamed'=>['zmieniono nazwę własnego profilu','eigenes Profil umbenannt'],'own profile deleted'=>['usunięto własny profil','eigenes Profil gelöscht'],
        'Work log of the team (without it: only own entries)'=>['Dziennik pracy zespołu (bez tego: tylko własne wpisy)','Arbeitsprotokoll des Teams (ohne: nur eigene Einträge)'],
        'Keep the work log for'=>['Przechowuj dziennik pracy przez','Arbeitsprotokoll aufbewahren für'],'%d days'=>['%d dni','%d Tage'],
        'Changes and logins of employees from the apps. Older entries are deleted in the background. Employees are informed in the privacy policy; export and erasure in Tools → Personal data.'=>['Zmiany i logowania pracowników z aplikacji. Starsze wpisy są kasowane w tle. Pracownicy są informowani w polityce prywatności; eksport i usuwanie w Narzędziach → Dane osobowe.','Änderungen und Anmeldungen der Mitarbeitenden aus den Apps. Ältere Einträge werden im Hintergrund gelöscht. Information in der Datenschutzerklärung; Export und Löschung unter Werkzeuge → Personenbezogene Daten.'],
        'Took over the packing of order %s'=>['Przejęto pakowanie zamówienia %s','Verpacken der Bestellung %s übernommen'],'Packed order %s'=>['Spakowano zamówienie %s','Bestellung %s verpackt'],'%1$s: changed %2$d'=>['%1$s: zmieniono %2$d','%1$s: geändert %2$d'],
        'MG OMS Desktop: employee account'=>['MG OMS Desktop: konto pracownika','MG OMS Desktop: Mitarbeiterkonto'],'MG OMS Desktop: work log'=>['MG OMS Desktop: dziennik pracy','MG OMS Desktop: Arbeitsprotokoll'],
        'Employee card'=>['Karta pracownika','Mitarbeiterkarte'],'yes'=>['tak','ja'],'no'=>['nie','nein'],'Time'=>['Czas','Zeit'],'Computer'=>['Komputer','Computer'],'Action'=>['Działanie','Aktion'],'Result'=>['Wynik','Ergebnis'],'Description'=>['Opis','Beschreibung'],
        'The employee account stays in the app (an administrator removes it in Settings → Accounts and profiles); its log entries are now anonymous.'=>['Konto pracownika zostaje w aplikacji (administrator usuwa je w Ustawieniach → Konta i profile); jego wpisy w dzienniku są teraz anonimowe.','Das Mitarbeiterkonto bleibt in der App (ein Administrator entfernt es unter Einstellungen → Konten und Profile); seine Protokolleinträge sind jetzt anonym.'],
        'MG OMS Desktop (employee accounts of the store apps): for each employee the store keeps the name, the profile, the last login and a work log of logins and changes made from the apps (time, computer, action, result). The log is kept for the period set by the administrator (by default 180 days) and then deleted. It contains no data of buyers. Employees can ask for an export or erasure of their data.'=>['MG OMS Desktop (konta pracowników aplikacji sklepu): dla każdego pracownika sklep przechowuje imię, profil, ostatnie logowanie i dziennik pracy z logowaniami i zmianami z aplikacji (czas, komputer, działanie, wynik). Dziennik jest przechowywany przez okres ustawiony przez administratora (domyślnie 180 dni), potem kasowany. Nie zawiera danych kupujących. Pracownik może poprosić o eksport albo usunięcie swoich danych.','MG OMS Desktop (Mitarbeiterkonten der Shop-Apps): Für jede Person speichert der Shop Name, Profil, letzte Anmeldung und ein Arbeitsprotokoll mit Anmeldungen und Änderungen aus den Apps (Zeit, Computer, Aktion, Ergebnis). Das Protokoll wird für den vom Administrator festgelegten Zeitraum (standardmäßig 180 Tage) aufbewahrt und dann gelöscht. Es enthält keine Käuferdaten. Mitarbeitende können Export oder Löschung ihrer Daten verlangen.'],
        'packed'=>['spakowano','verpackt'],'took over packing'=>['przejęto pakowanie','Verpacken übernommen'],
        'Settings of the account'=>['Ustawienia konta','Kontoeinstellungen'],
        'Form of address'=>['Forma zwracania się','Anrede'],
        'he (masculine forms)'=>['on (formy męskie)','er (männliche Formen)'],
        'she (feminine forms)'=>['ona (formy żeńskie)','sie (weibliche Formen)'],
        'neutral'=>['neutralnie','neutral'],
        'Activity of employees: logins, time in the app (only profiles based on Administrator)'=>['Aktywność pracowników: logowania, czas w aplikacji (tylko profile oparte na Administratorze)','Aktivität der Mitarbeitenden: Anmeldungen, Zeit in der App (nur Profile auf Basis Administrator)'],
        'Record the activity of employees'=>['Zapisuj aktywność pracowników','Aktivität der Mitarbeitenden aufzeichnen'],
        'Off by default. When on, the apps report every few minutes only whether the employee is active or idle; the administrator sees the time in the app per day and computer. This is monitoring of employees: before turning it on, inform the employees in advance (for example in the work regulations) and keep it only as long as needed. The app shows the employee that the activity is recorded.'=>['Domyślnie wyłączone. Po włączeniu aplikacje co kilka minut zgłaszają tylko, czy pracownik jest aktywny, czy bez ruchu; administrator widzi czas w aplikacji według dnia i komputera. To monitorowanie pracowników: przed włączeniem uprzedź pracowników (np. w regulaminie pracy) i trzymaj dane tylko tak długo, jak trzeba. Aplikacja pokazuje pracownikowi, że aktywność jest zapisywana.','Standardmäßig aus. Wenn eingeschaltet, melden die Apps alle paar Minuten nur, ob die Person aktiv oder inaktiv ist; der Administrator sieht die Zeit in der App je Tag und Computer. Das ist Mitarbeiterüberwachung: Informieren Sie die Mitarbeitenden vorher (z. B. in der Arbeitsordnung) und speichern Sie nur so lange wie nötig. Die App zeigt der Person, dass die Aktivität aufgezeichnet wird.'],
        'MG OMS Desktop: activity'=>['MG OMS Desktop: aktywność','MG OMS Desktop: Aktivität'],'Day'=>['Dzień','Tag'],'Active (minutes)'=>['Aktywny (minuty)','Aktiv (Minuten)'],'Idle (minutes)'=>['Bez ruchu (minuty)','Inaktiv (Minuten)'],
        'The store also records the activity of employees in the apps (time active and idle per day and computer, logins and logouts with the reason); employees were informed about it in advance. Only the administrator sees it. It is kept as long as the work log.'=>['Sklep zapisuje też aktywność pracowników w aplikacjach (czas aktywny i bez ruchu według dnia i komputera, logowania i wylogowania z powodem); pracownicy zostali o tym wcześniej uprzedzeni. Widzi ją tylko administrator. Jest przechowywana tak długo jak dziennik pracy.','Der Shop zeichnet außerdem die Aktivität der Mitarbeitenden in den Apps auf (aktive und inaktive Zeit je Tag und Computer, An- und Abmeldungen mit Grund); die Mitarbeitenden wurden vorher informiert. Nur der Administrator sieht sie. Sie wird so lange wie das Arbeitsprotokoll aufbewahrt.'],
        'activity recording on'=>['zapis aktywności włączony','Aktivitätsaufzeichnung an'],'activity recording off'=>['zapis aktywności wyłączony','Aktivitätsaufzeichnung aus'],
        'Delete the collected activity data'=>['Usuń zebrane dane aktywności','Gesammelte Aktivitätsdaten löschen'],
        'Entries to delete: %d (one entry = one employee, computer and day). Accounts:'=>['Wpisy do usunięcia: %d (jeden wpis = jeden pracownik, komputer i dzień). Konta:','Zu löschende Einträge: %d (ein Eintrag = eine Person, ein Computer, ein Tag). Konten:'],
        'This cannot be undone. Logins and the work log stay.'=>['Tego nie da się cofnąć. Logowania i dziennik pracy zostają.','Das kann nicht rückgängig gemacht werden. Anmeldungen und das Arbeitsprotokoll bleiben.'],
        'Yes, delete the activity data'=>['Tak, usuń dane aktywności','Ja, Aktivitätsdaten löschen'],'collected activity data deleted'=>['usunięto zebrane dane aktywności','gesammelte Aktivitätsdaten gelöscht'],
        'One login per account'=>['Jedno logowanie na konto','Eine Anmeldung pro Konto'],
        'On (default): when an employee logs in on another computer, the app logs them out everywhere else and says where they logged in.'=>['Włączone (domyślnie): gdy pracownik zaloguje się na innym komputerze, aplikacja wyloguje go wszędzie indziej i powie, gdzie się zalogował.','Ein (Standard): Meldet sich eine Person an einem anderen Computer an, meldet die App sie überall sonst ab und zeigt, wo sie sich angemeldet hat.'],
        'logged out on other computers after a login on this one'=>['wylogowano na innych komputerach po logowaniu na tym','an anderen Computern abgemeldet nach Anmeldung an diesem'],
    ];

    private static $dir='';
    /** Sesja tego żądania: ['sid','u','acc','prawa'] albo null; false = nagłówek był, ale sesja jest zła albo wygasła. */
    private static $sess=null;
    private static $sess_checked=false;
    /** Gdy sesję zakończyło logowanie tego konta na innym komputerze: nazwa tamtego komputera. */
    private static $elsewhere=null;
    /** Uprawnienia dodane albo odebrane kontu na czas jednego wywołania modułu: ['u','grant','deny']. */
    private static $as=null;
    private static $notice='';
    private static $notice_ok=false;
    /** Hasło utworzone w tym żądaniu (pokazywane raz). */
    private static $password=null;
    /** Podgląd rozesłania w tym żądaniu: ['profil','konta','token']. */
    private static $preview=null;
    /** Podgląd usunięcia własnego profilu z przeniesieniem kont: ['profil','cel','konta','token']. */
    private static $del_preview=null;
    /** Kontekst wywołania zadania z aplikacji (dla dziennika modułu): ['aplikacja','konto','nazwa','komputer','zadanie'] albo null. */
    private static $ctx=null;
    /** Karta wydana w tym żądaniu (kod pokazany raz, do wydruku): ['name','profil','code']. */
    private static $card=null;

    public static function boot($dir){
        self::$dir=$dir;
        add_action('load-toplevel_page_'.MGOMS_Center::SLUG,[__CLASS__,'handle_post'],6);
        add_action('deleted_user',[__CLASS__,'on_deleted_user']);
        // 1.6.3: po spakowaniu (także poza aplikacją, hak MG Zamówień) dzisiejszy dzień „Moja praca” i zespołu liczy się od nowa.
        add_action('mgoms_orders_packed',[__CLASS__,'day_cache_clear'],10,0);
        // Dziennik pracy: zadanie sprzątania wraca samo, gdyby zginęło (np. przenosiny sklepu).
        if(get_option('mgoms_center_desktop_db','')===self::DB_VER&&function_exists('wp_next_scheduled')&&!wp_next_scheduled('mgoms_center_desktop_sprzatanie'))wp_schedule_event(time()+HOUR_IN_SECONDS,'daily','mgoms_center_desktop_sprzatanie');
    }

    /* ===================== Teksty i dane ===================== */

    public static function x($en){
        $lang=MGOMS_Orders_Api_Mobile::lang()??MGOMS_Orders_Api_Mobile::admin_lang();
        if($lang!=='en'&&isset(self::TR[$en])){$t=self::TR[$en][$lang==='pl'?0:1];return $t!==''?$t:$en;}
        return MGOMS_Orders_Api_Mobile::x($en);
    }
    private static function txt($s,$max=300){ return MGOMS_Orders_Api_Mobile::txt($s,$max); }
    public static function settings(){
        $s=get_option(self::OPT_SET,[]);
        $s=is_array($s)?$s:[];
        $idle=(int)($s['bezczynnosc']??30);
        return ['tryb'=>($s['tryb']??'')==='nazwa'?'nazwa':'lista','bezczynnosc'=>in_array($idle,self::IDLE,true)?$idle:30,'wymagaj'=>!empty($s['wymagaj']),'jedno'=>!array_key_exists('jedno',$s)||!empty($s['jedno']),'dziennik_dni'=>in_array((int)($s['dziennik_dni']??180),self::KEEP,true)?(int)($s['dziennik_dni']??180):180,'aktywnosc'=>!empty($s['aktywnosc'])];
    }
    /** Profile: prawa i ustawienia domyślne (zapis administratora albo gotowe wartości). */
    private static $prof_cache=null;
    /** Konto utworzone kreatorem w tym żądaniu (krok 5): ['name','login','profil','komputery']. */
    private static $created=null;
    /** Identyfikator komputera bieżącego żądania aplikacji (dziennik pracy i aktywność). */
    private static $dev_id='';
    /** Podgląd usunięcia zebranych danych aktywności: ['wiersze','konta','token']. */
    private static $purge_preview=null;
    public static function profiles(){
        $p=get_option(self::OPT_PROFILES,[]);
        $p=is_array($p)?$p:[];
        // Pamięć w obrębie żądania (profiles() woła każde acc()); odświeża się sama, gdy zmieni się zapisana opcja.
        $key=md5((string)maybe_serialize($p).'|'.(MGOMS_Orders_Api_Mobile::lang()??''));
        if(self::$prof_cache&&self::$prof_cache[0]===$key)return self::$prof_cache[1];
        $out=[];
        foreach(array_keys(self::PROFILES) as $id){
            $stored=$p[$id]['prawa']??null;
            // 1.5.0: dawne „zespół” obejmowało przejmowanie pakowania; zapis sprzed 1.5.0 dostaje „przejmowanie”, żeby nic nie zniknęło. Nowe prawa zapisu nie włączają się same.
            if(is_array($stored)&&(int)($p[$id]['w']??1)<2&&in_array('zespol',$stored,true))$stored[]='przejmowanie';
            $r=is_array($stored)?array_values(array_intersect(array_keys(self::RIGHTS),$stored)):self::DEFAULT_RIGHTS[$id];
            $u=is_array($p[$id]['ustawienia']??null)?self::clean_settings($p[$id]['ustawienia'],self::PRESETS[$id]):self::PRESETS[$id];
            $out[$id]=['prawa'=>$r,'ustawienia'=>$u,'baza'=>$id,'nazwa'=>self::x(self::PROFILES[$id]),'wlasny'=>false];
        }
        // 1.5.1 (właściciel 28.11.2026): własne profile administratora: kopia gotowego albo własnego, własna nazwa, zapamiętana baza (gotowy profil).
        foreach($p as $id=>$x){
            if(!is_string($id)||!preg_match('/^w_[a-f0-9]{8}\z/',$id)||!is_array($x)||!isset(self::PROFILES[$x['baza']??'']))continue;
            $base=$x['baza'];
            $r=is_array($x['prawa']??null)?array_values(array_intersect(array_keys(self::RIGHTS),$x['prawa'])):self::DEFAULT_RIGHTS[$base];
            $u=is_array($x['ustawienia']??null)?self::clean_settings($x['ustawienia'],self::PRESETS[$base]):self::PRESETS[$base];
            $out[$id]=['prawa'=>$r,'ustawienia'=>$u,'baza'=>$base,'nazwa'=>self::txt($x['nazwa']??'',40),'wlasny'=>true];
        }
        self::$prof_cache=[$key,$out];
        return $out;
    }
    const MAX_OWN_PROFILES=20;
    private static function profile_name($id){ $p=self::profiles(); return $p[$id]['nazwa']??self::x('Warehouse worker'); }
    private static function profile_base($id){ $p=self::profiles(); return $p[$id]['baza']??'magazynier'; }
    /**
     * Ustawienia konta z wejścia (aplikacja albo pulpit): tylko znane pola i wartości, bez danych sklepu. $base = wartości brakujących pól.
     * menu: [{id, nazwa?, ukryte?}] do 40 pozycji; powiadomienia i banery_ukryte: listy identyfikatorów do 100.
     */
    public static function clean_settings($in,$base){
        $in=is_array($in)?$in:[];
        $out=is_array($base)?$base:[];
        if(isset($in['start'])&&is_string($in['start'])&&isset(self::STARTS[$in['start']]))$out['start']=$in['start'];
        if(isset($in['tekst'])&&is_numeric($in['tekst']))$out['tekst']=max(100,min(200,(int)round(((int)$in['tekst'])/10)*10));
        foreach(self::BOOLS as $k)if(array_key_exists($k,$in)&&is_scalar($in[$k]))$out[$k]=filter_var($in[$k],FILTER_VALIDATE_BOOLEAN);
        if(isset($in['motyw'])&&is_string($in['motyw'])&&in_array($in['motyw'],self::THEMES,true))$out['motyw']=$in['motyw'];
        // Jak aplikacja zwraca się do pracownika (1.6.1, właściciel 28.11.2026 „Tak, do 0.9”): „on”, „ona” albo „” (neutralnie, domyślnie). Ustawia sam pracownik w aplikacji.
        if(isset($in['forma'])&&is_string($in['forma'])&&in_array($in['forma'],self::FORMS,true))$out['forma']=$in['forma'];
        // Menu w formacie aplikacji ({nazwy, grupy, kolejnosc, ukryte}, prośba czatu MG OMS Desktop 28.11.2026): łącznik go nie interpretuje,
        // tylko sprawdza: same napisy (bez HTML), klucze-identyfikatory, najwyżej 3 poziomy i 16 KB. Inny kształt = menu bez zmian.
        if(array_key_exists('menu',$in)){
            $menu=self::plain($in['menu'],0);
            if(is_array($menu)&&strlen((string)wp_json_encode($menu))<=16384)$out['menu']=$menu;
        }
        // Przypięte kafle pulpitu konta (lista identyfikatorów albo obiekt aplikacji, prośba MENADŻERA 28.11.2026): tylko napisy, do 4 KB.
        if(array_key_exists('pulpit',$in)){
            $tiles=self::plain($in['pulpit'],3); // płasko: lista albo obiekt napisów
            if(is_array($tiles)&&strlen((string)wp_json_encode($tiles))<=4096)$out['pulpit']=$tiles;
        }
        // Skróty klawiszowe konta {dzialanie: klawisz} (prośba czatu MG OMS Desktop 28.11.2026): tylko napisy, do 4 KB.
        // Osiągnięcia konta (1.6.8, prośba MG OMS Desktop): format aplikacji, łącznik tylko przechowuje: same napisy, do 4 poziomów, do 8 KB.
        if(array_key_exists('osiagniecia',$in)){
            $ach=self::plain($in['osiagniecia'],0);
            if(is_array($ach)&&strlen((string)wp_json_encode($ach))<=8192)$out['osiagniecia']=$ach;
        }
        if(array_key_exists('skroty',$in)){
            $keys=self::plain($in['skroty'],3);
            if(is_array($keys)&&strlen((string)wp_json_encode($keys))<=4096)$out['skroty']=$keys;
        }
        foreach(['powiadomienia','banery_ukryte'] as $k){
            if(!array_key_exists($k,$in))continue;
            $ids=[];
            foreach(array_slice(is_array($in[$k])?$in[$k]:[],0,100) as $v)if(is_string($v)&&preg_match('/^[a-z0-9._-]{1,60}\z/',$v))$ids[$v]=true;
            $out[$k]=array_keys($ids);
        }
        return $out;
    }
    /** Drzewo napisów z wejścia (menu konta): klucze [A-Za-z0-9_.-]{1,60}, liście napisy do 100 znaków bez HTML; inne wartości pomijane. */
    private static function plain($v,$depth){
        if(!is_array($v)||$depth>3||count($v)>200)return null;
        $out=[];
        $list=array_keys($v)===range(0,count($v)-1);
        foreach($v as $k=>$x){
            if(!$list&&!preg_match('/^[A-Za-z0-9_.-]{1,60}\z/',(string)$k))continue;
            if(is_string($x))$x=self::txt($x,100);
            elseif(is_array($x)){$x=self::plain($x,$depth+1);if($x===null)continue;}
            else continue;
            if($list)$out[]=$x;else $out[(string)$k]=$x;
        }
        return $out;
    }
    private static function acc($user){
        $id=$user instanceof WP_User?$user->ID:(int)$user;
        $a=$id?get_user_meta($id,self::META,true):null;
        if(!is_array($a)||!isset(self::profiles()[$a['profil']??'']))return null;
        $u=get_user_meta($id,self::META_UST,true);
        $a['ust']=is_array($u)?$u:(is_array($a['ust']??null)?$a['ust']:[]);
        $a['ost']=(int)get_user_meta($id,self::META_OST,true);
        $a['pin']=(string)get_user_meta($id,self::META_PIN,true);
        return $a;
    }
    /** Zapis administratora (profil, hasło, wyłączenie, komputery, wersja): bez ustawień i ostatniego logowania. */
    private static function save_acc($uid,$a){ unset($a['ust'],$a['ost'],$a['pin']); return (bool)update_user_meta($uid,self::META,$a); }
    /** Konto po kodzie karty (w bazie tylko skrót kodu) albo null. */
    private static function user_by_card($code){
        if(!preg_match('/^MGK-[A-Z2-7]{16}\z/',$code))return null;
        $h=hash('sha256',$code);
        foreach(self::accounts_list() as $x)if(is_string($x['acc']['karta']??null)&&hash_equals($x['acc']['karta'],$h))return $x['user'];
        return null;
    }
    private static function new_card_code(){
        $abc='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out='';
        for($i=0;$i<16;$i++)$out.=$abc[random_int(0,31)];
        return 'MGK-'.$out;
    }
    /** Kod kreskowy Code 128 B jako SVG (tylko liczby i stałe znaczniki); '' dla tekstu spoza ASCII. */
    public static function barcode_svg($text,$height=64,$module=2){
        if($text===''||strlen($text)>40||!preg_match('/^[\x20-\x7E]+\z/',$text))return '';
        $sum=104;
        $w=self::C128[104];
        foreach(str_split($text) as $i=>$ch){$v=ord($ch)-32;$sum+=($i+1)*$v;$w.=self::C128[$v];}
        $w.=self::C128[$sum%103].'2331112';
        $x=10;$rects='';
        foreach(str_split($w) as $i=>$n){$n=(int)$n;if($i%2===0)$rects.='<rect x="'.($x*$module).'" y="0" width="'.($n*$module).'" height="'.(int)$height.'"/>';$x+=$n;}
        $total=($x+10)*$module;
        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$total.'" height="'.(int)$height.'" viewBox="0 0 '.$total.' '.(int)$height.'" role="img" aria-label="'.esc_attr($text).'"><rect width="100%" height="100%" fill="#fff"/><g fill="#000">'.$rects.'</g></svg>';
    }
    private static function save_ust($uid,$u){ update_user_meta($uid,self::META_UST,is_array($u)?$u:[]); }
    public static function is_worker($user){ return $user instanceof WP_User&&in_array(self::ROLE,(array)$user->roles,true); }
    public static function any_account(){
        return (bool)get_users(['meta_key'=>self::META,'number'=>1,'fields'=>'ID']); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- jedno sprawdzenie, czy są konta
    }
    private static function allowed_on($a,$device_id){
        return ($a['komputery']??null)===null||in_array((string)$device_id,(array)$a['komputery'],true);
    }
    /** Wpis w dzienniku kont i logowań. $actor=0: aplikacja albo system. */
    private static function log($action,$account,$info='',$actor=null){
        // 1.5.1: logowania idą do dziennika pracy (tabela z okresem przechowywania), zmiany kont administratora zostają w opcji.
        if(in_array($action,['login','failed','blocked','blocked_all','pin_locked','logout','elsewhere','check'],true)){self::work(['rodzaj'=>'logowanie','akcja'=>$action,'konto'=>(int)$account,'komputer'=>$info]);return;}
        $opt=in_array($action,['task','task_undo'],true)?self::OPT_LOG_OPS:self::OPT_LOG;
        $log=get_option($opt,[]);
        $log=is_array($log)?$log:[];
        array_unshift($log,['t'=>time(),'u'=>$actor===null?get_current_user_id():(int)$actor,'k'=>(int)$account,'a'=>(string)$action,'i'=>self::txt($info,300)]);
        update_option($opt,array_slice($log,0,300),false);
    }
    /** Oba dzienniki razem, od najnowszego. */
    public static function log_all(){
        $all=array_merge((array)get_option(self::OPT_LOG,[]),(array)get_option(self::OPT_LOG_IN,[]),(array)get_option(self::OPT_LOG_OPS,[]),self::work_recent());
        $all=array_values(array_filter($all,'is_array'));
        usort($all,static fn($a,$b)=>(int)($b['t']??0)<=>(int)($a['t']??0));
        return $all;
    }
    /**
     * Liczniki prób logowania: $bump = klucze do zwiększenia (przed sprawdzeniem hasła), $clear = do usunięcia, $down = do zmniejszenia.
     * Zwraca klucz, który już osiągnął limit (wtedy nic nie zwiększa), albo ''. Zapis porównaj-i-zamień: równoległe próby liczą się wszystkie.
     */
    private static function tries($bump,$clear=[],$down=[]){
        for($try=0;$try<20;$try++){
            if($try)usleep(random_int(5000,40000)); // równoległe próby: krótka losowa przerwa przed ponowieniem
            $raw=MGOMS_Orders_Api_Mobile::raw(self::OPT_TRIES);
            $all=MGOMS_Orders_Api_Mobile::unpack($raw);
            $now=time();
            foreach($all as $k=>$e)if(!is_array($e)||$now-(int)($e['s']??0)>self::BLOCK)unset($all[$k]);
            $hit='';
            foreach($bump as $k=>$max)if((int)($all[$k]['n']??0)>=$max){$hit=$k;break;}
            if($hit==='')foreach($bump as $k=>$max)$all[$k]=['n'=>(int)($all[$k]['n']??0)+1,'s'=>(int)($all[$k]['s']??$now)];
            foreach($clear as $k)unset($all[$k]);
            foreach($down as $k)if(isset($all[$k]))$all[$k]['n']=max(0,(int)$all[$k]['n']-1);
            if($all===MGOMS_Orders_Api_Mobile::unpack($raw)||MGOMS_Orders_Api_Mobile::swap(self::OPT_TRIES,$raw,$all))return [$hit,$all];
        }
        return ['busy',[]];
    }
    /** 1.6.11: licznik błędnych PIN-ów konta: $inc=true zwiększa i zwraca nową liczbę, false zeruje (bez zapisu, gdy nic nie ma). */
    private static function pin_fails($uid,$inc){
        $uid=(int)$uid;
        for($try=0;$try<20;$try++){
            if($try)usleep(random_int(5000,40000));
            $raw=MGOMS_Orders_Api_Mobile::raw(self::OPT_PIN_FAILS);
            $all=MGOMS_Orders_Api_Mobile::unpack($raw);
            if(!$inc&&!isset($all[$uid]))return 0;
            if($inc)$all[$uid]=(int)($all[$uid]??0)+1;else unset($all[$uid]);
            if(MGOMS_Orders_Api_Mobile::swap(self::OPT_PIN_FAILS,$raw,$all))return (int)($all[$uid]??0);
        }
        return $inc?self::PIN_FAILS:0; // stały konflikt zapisu: zamknięte bezpiecznie (jak przy wyczerpaniu limitu)
    }
    /** 1.6.11: PIN karty wyłączony (wpis w dzienniku); karta działa znowu po zalogowaniu hasłem i ustawieniu nowego PIN-u. */
    private static function pin_off($uid,$computer){
        delete_user_meta((int)$uid,self::META_PIN);
        self::pin_fails($uid,false);
        self::log('pin_locked',(int)$uid,(string)$computer,0);
    }
    /** 1.6.10: nowe hasło od administratora zdejmuje blokady logowania tego konta (licznik ponad komputerami i liczniki na komputerach). */
    private static function unblock($uid){
        [,$all]=self::tries([]);
        $tail=md5('u:'.(int)$uid);
        $keys=['a'.$tail];
        foreach(array_keys($all) as $k){$k=(string)$k;if($k!==''&&$k[0]==='n'&&substr($k,-32)===$tail)$keys[]=$k;}
        self::tries([],$keys);
    }

    /* ===================== Sesje ===================== */

    private static function sessions_mutate($fn){
        for($try=0;$try<6;$try++){
            $raw=MGOMS_Orders_Api_Mobile::raw(self::OPT_SESSIONS);
            $all=MGOMS_Orders_Api_Mobile::unpack($raw);
            $now=time();
            $idle=self::settings()['bezczynnosc']*MINUTE_IN_SECONDS;
            // Ślad sesji zakończonej logowaniem na innym komputerze ('gdzie') zostaje 12 h, żeby stara sesja dostała 401 sesja_gdzie_indziej.
            $gone=[];
            foreach($all as $id=>$s)if(!is_array($s)||$now-(int)($s['t']??0)>self::TTL||(!isset($s['gdzie'])&&$now-(int)($s['w']??0)>$idle)){
                if(is_array($s)&&!isset($s['gdzie']))$gone[]=[(int)($s['u']??0),(string)($s['k']??''),$now-(int)($s['t']??0)>self::TTL?'12h':'bezczynnosc',min((int)($s['w']??0)+$idle,(int)($s['t']??0)+self::TTL)];
                unset($all[$id]);
            }
            $res=$fn($all);
            if(MGOMS_Orders_Api_Mobile::swap(self::OPT_SESSIONS,$raw,$all)){
                // Sesja wygasła (bezczynność albo 12 h): wpis „wylogowano” z powodem, po udanym zapisie (bez powtórek przy ponowieniu).
                if($gone){$devs=MGOMS_Orders_Api_Mobile::devices();foreach($gone as [$gu,$gk,$why,$gt])if($gu)self::work(['t'=>$gt,'urzadzenie'=>$gk,'rodzaj'=>'logowanie','akcja'=>'logout','konto'=>$gu,'komputer'=>(string)($devs[$gk]['nazwa']??''),'szczegol'=>$why]);}
                return $res;
            }
        }
        return null;
    }
    /** Kończy sesje konta (zmiana profilu, hasła, komputerów, wyłączenie, usunięcie). */
    private static function end_sessions($uid){
        self::sessions_mutate(static function(&$all)use($uid){foreach($all as $id=>$s)if((int)($s['u']??0)===(int)$uid)unset($all[$id]);return true;});
    }
    public static function on_deleted_user($user_id){
        try{
            self::end_sessions($user_id);
            self::pin_fails($user_id,false);
            self::log('deleted',$user_id,'',0);
            global $wpdb;
            self::activity_delete($user_id);
            // Usunięty użytkownik: wpisy dziennika pracy stają się anonimowe (RODO).
            if(get_option('mgoms_center_desktop_db','')===self::DB_VER)$wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}mgoms_desktop_dziennik SET konto=0, nazwa=%s, cofnal=IF(cofnal=%d,0,cofnal) WHERE konto = %d OR cofnal = %d",'',(int)$user_id,(int)$user_id,(int)$user_id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy
        }catch(Throwable $e){} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- usuwanie konta nie może się przez to zatrzymać
    }
    /**
     * Sesja z nagłówka X-MGOMS-Session dla komputera tego żądania. Wynik: tablica sesji, null (bez nagłówka) albo false (zła, wygasła,
     * konto wyłączone, usunięte, z innego komputera albo zmienione od zalogowania). „Ostatnio” zapisuje najwyżej raz na minutę.
     */
    public static function session($req,$d){
        if(self::$sess_checked)return self::$sess;
        self::$sess_checked=true;
        $h=(string)$req->get_header('x_mgoms_session');
        if($h==='')return self::$sess=null;
        if(!preg_match('/^mgs1_([a-f0-9]{12})_([A-Za-z0-9_-]{43})\z/',$h,$m))return self::$sess=false;
        $all=MGOMS_Orders_Api_Mobile::unpack(MGOMS_Orders_Api_Mobile::raw(self::OPT_SESSIONS));
        $s=$all[$m[1]]??null;
        $now=time();
        if(!is_array($s)||!hash_equals((string)($s['h']??''),hash('sha256',$m[2]))||(string)($s['k']??'')!==(string)($d['id']??'-'))return self::$sess=false;
        if(isset($s['gdzie'])){self::$elsewhere=self::txt($s['gdzie'],60);return self::$sess=false;}
        if($now-(int)$s['t']>self::TTL||$now-(int)$s['w']>self::settings()['bezczynnosc']*MINUTE_IN_SECONDS)return self::$sess=false;
        $user=get_userdata((int)$s['u']);
        $a=$user?self::acc($user):null;
        if(!$a||!empty($a['wyl'])||(int)($a['v']??0)!==(int)($s['v']??-1)||!self::allowed_on($a,$d['id']))return self::$sess=false;
        // Znacznik „bez ruchu” (POST /konto/aktywnosc) nie przedłuża sesji: bezczynny komputer wyloguje się jak bez aplikacji.
        $idle_ping=self::rel($req)==='/konto/aktywnosc'&&(self::body($req)['stan']??'')!=='aktywny';
        if(!$idle_ping&&$now-(int)$s['w']>=MINUTE_IN_SECONDS){
            $sid=$m[1];
            self::sessions_mutate(static function(&$all)use($sid,$now){if(isset($all[$sid]))$all[$sid]['w']=$now;return true;});
        }
        return self::$sess=['sid'=>$m[1],'u'=>(int)$user->ID,'user'=>$user,'acc'=>$a,'prawa'=>self::rights($a,$user,$d)];
    }
    /**
     * Prawa konta na tym komputerze: profil ∩ zakres komputera ∩ (dla istniejącego konta WordPressa) jego uprawnienia.
     * Pakowanie i zespół wymagają uprawnienia komputera „pakowanie” i zamówień w zakresie.
     */
    public static function rights($a,$user,$d){
        $profile=self::profiles()[$a['profil']]['prawa'];
        $scope=MGOMS_Orders_Api_Mobile::effective(MGOMS_Orders_Api_Mobile::scope($d),(int)$d['user']);
        $caps=['zamowienia'=>'edit_shop_orders','kompletacja'=>'edit_shop_orders','pakowanie'=>'edit_shop_orders','produkty'=>'edit_products','statystyki'=>'view_woocommerce_reports','kwoty'=>'edit_shop_orders','dane_kupujacych'=>'edit_shop_orders','dane_wysylki'=>'edit_shop_orders','zespol'=>'manage_woocommerce','dziennik_zespolu'=>'edit_shop_orders','aktywnosc_zespolu'=>'manage_options','stan'=>'manage_woocommerce','pulpit'=>'manage_woocommerce',
            'przejmowanie'=>'manage_woocommerce','zamowienia_zmiana'=>'edit_shop_orders','produkty_zmiana'=>'edit_products','ceny'=>'edit_products','oferty'=>'edit_products','tresci'=>'edit_posts'];
        $worker=self::is_worker($user);
        $out=[];
        foreach(array_keys(self::RIGHTS) as $r){
            if(!in_array($r,$profile,true))continue;
            if($r==='pulpit')$ok=$scope['moduly']===null||$scope['moduly']!==[];
            elseif($r==='pakowanie'||$r==='przejmowanie')$ok=!empty($scope['pakowanie'])&&!empty($scope['zamowienia']);
            elseif($r==='zespol')$ok=!empty($scope['zamowienia']);
            elseif($r==='dziennik_zespolu')$ok=true; // dziennik pracy: dane pracowników, nie sklepu (zakres komputera go nie dotyczy)
            elseif($r==='aktywnosc_zespolu')$ok=self::profile_base($a['profil'])==='administrator'; // aktywność pracowników tylko dla Administratora (właściciel 28.11.2026)
            elseif(in_array($r,self::WRITE,true))$ok=!empty($scope['zapis']); // zapis przez zadania modułów tylko z uprawnieniem komputera „zapis”
            else $ok=!empty($scope[$r]);
            if($ok&&!$worker&&!user_can($user,$caps[$r]))$ok=false;
            if($ok)$out[]=$r;
        }
        if(!in_array('pakowanie',$out,true))$out=array_values(array_diff($out,['przejmowanie']));
        return $out;
    }
    private static function has($r){ return is_array(self::$sess)&&in_array($r,self::$sess['prawa'],true); }

    /* ===================== Bramka i trasy ===================== */

    /** Względna trasa przestrzeni (np. '/konto/logowanie') albo ''. */
    private static function rel($request){
        $route=(string)$request->get_route();
        $base='/'.MGOMS_Orders_Api_Mobile::NS;
        return strpos($route,$base.'/')===0?substr($route,strlen($base)):'';
    }
    /** Czy to trasa tej części (desktop). 1.6.10: pierwszy człon brany z kluczy ROUTES (jedno źródło listy tras). */
    public static function is_route($request){
        $rel=self::rel($request);
        if($rel==='')return false;
        $seg=explode('/',$rel)[1]??'';
        if($seg==='')return false;
        foreach(array_keys(self::ROUTES) as $pat)if((explode('/',$pat)[1]??'')===$seg)return true;
        return false;
    }
    private static function spec($rel,$method){
        foreach(self::ROUTES as $pattern=>$list){
            if(!preg_match('#^'.$pattern.'\z#',$rel))continue;
            foreach($list as $r)if($r[0]===$method||($method==='HEAD'&&$r[0]==='GET'))return $r;
            return false;
        }
        return null;
    }
    private static function err($code,$status,$extra=[]){ return new WP_REST_Response(['api'=>MGOMS_Orders_Api_Mobile::API,'kod'=>$code]+$extra,$status); }
    /** 401 dla złej sesji: `sesja_gdzie_indziej` z nazwą komputera, gdy konto zalogowało się gdzie indziej, inaczej `sesja`. */
    private static function no_session(){ return self::$elsewhere!==null?self::err('sesja_gdzie_indziej',401,['komputer'=>self::$elsewhere]):self::err('sesja',401); }
    /**
     * Bramka tras tej części (wołana z MGOMS_Orders_Api_Mobile::gate po sprawdzeniu klucza): tylko komputer, tylko znana metoda,
     * sesja tam, gdzie jest wymagana, limit zapisów 60 na minutę na komputer.
     */
    public static function gate($request,$d){
        if(MGOMS_Orders_Api_Mobile::kind($d)!=='komputer')return self::err('nie_ma',404);
        $spec=self::spec(self::rel($request),$request->get_method());
        if(!$spec)return self::err('nie_ma',404);
        if($spec[2]&&!is_array(self::session($request,$d)))return self::no_session();
        if($spec[0]==='POST'){
            if(strlen((string)$request->get_body())>20000)return self::err('zle_parametry',400);
            if(!MGOMS_Orders_Api_Mobile::throttle($d,'w',60))return self::err('limit',429);
        }
        return null;
    }
    /** Bramka zwykłych tras (pulpit, zamówienia…) dla komputera: zła sesja = 401 `sesja`; przy „wymagaj logowania” bez sesji tylko /info. */
    public static function old_gate($request,$d){
        if(MGOMS_Orders_Api_Mobile::kind($d)!=='komputer')return null;
        $s=self::session($request,$d);
        if($s===false)return self::no_session();
        if($s===null&&self::settings()['wymagaj']&&self::rel($request)!=='/info')return self::err('sesja',401);
        return null;
    }
    /** Zakres zwykłej trasy dla zalogowanego pracownika: zakres komputera ∩ prawa profilu; karty modułów tylko z prawem `pulpit`. */
    public static function narrow($s,$method){
        if(!is_array(self::$sess))return $s;
        foreach(array_merge(MGOMS_Orders_Api_Mobile::SCOPES,['dane_kupujacych','dane_wysylki']) as $k)$s[$k]=!empty($s[$k])&&self::has($k);
        if(in_array($method,['pulpit','karta','dziennik'],true)&&!self::has('pulpit'))return self::err('poza_zakresem',403);
        return $s;
    }
    /** Pola /info dla komputera. */
    public static function info_fields($d){
        $set=self::settings();
        $out=['konta'=>self::any_account(),'logowanie_wymagane'=>$set['wymagaj'],'tryb_logowania'=>$set['tryb'],'bezczynnosc'=>$set['bezczynnosc'],'pakowanie'=>!empty(MGOMS_Orders_Api_Mobile::scope($d)['pakowanie'])&&self::packing_cb('kolejka')!==null,'stanowisko'=>!empty(MGOMS_Orders_Api_Mobile::scope($d)['stanowisko'])];
        // 1.6.8 (prośba MG OMS Desktop): wersje modułów MG (bez prawa „pulpit”: to nie dane sklepu) i przyczyna wyłączonego pakowania.
        $ver=[];
        foreach(MGOMS_Orders_Api_Mobile::modules() as $id=>$m){$v=trim((string)($m['version']??''));if($v!==''&&preg_match('/^[0-9A-Za-z.+-]{1,20}\z/',$v))$ver[(string)$id]=$v;}
        $out['wersje_modulow']=(object)$ver;
        $sc=MGOMS_Orders_Api_Mobile::scope($d);
        $out['pakowanie_powod']=$out['pakowanie']?null:(empty($sc['pakowanie'])?'komputer':(self::packing_cb('kolejka')===null?'modul':(empty($sc['zamowienia'])?'zakres':null)));
        if(is_array(self::$sess))$out['konto']=self::me_out();
        // 2.0 (prośba MG OMS Desktop, projekt łącznika 2.0): co ten sklep umie (zamiast zgadywania po numerach wersji modułów),
        // lista kont do ekranu logowania w tym samym zapytaniu (bez drugiego) i adresy ekranów panelu do otwarcia z aplikacji.
        $f=['konta','dziennik_pracy','karta_pracownika','aktywnosc','zadania','osiagniecia','karta_z_pinem'];
        if($out['pakowanie'])$f[]='pakowanie';
        if($out['pakowanie']&&has_filter('mgoms_order_labels'))$f[]='etykiety';
        $out['funkcje']=$f;
        if(!is_array(self::$sess)){$l=self::login_list(null,$d);$out['logowanie_konta']=$l['tryb']==='lista'?$l['konta']:[];}
        $out['panel']=['komputery'=>MGOMS_Center::url().'&tab=apps#mgoms-pane-computers','konta'=>MGOMS_Center::url().'&tab=apps#mgoms-pane-accounts','telefony'=>MGOMS_Center::url().'&tab=apps#mgoms-pane-phones'];
        return $out;
    }
    public static function routes(){
        foreach(self::ROUTES as $route=>$list)foreach($list as $r){
            $fn=$r[1];
            register_rest_route(MGOMS_Orders_Api_Mobile::NS,$route,['methods'=>$r[0],'callback'=>static fn($req)=>self::handle($fn,$req),'permission_callback'=>['MGOMS_Orders_Api_Mobile','permission'],'show_in_index'=>false]);
        }
    }
    private static function handle($fn,$req){
        $d=MGOMS_Orders_Api_Mobile::device();
        if(!$d)return self::err('klucz',401);
        // 1.6.10: druga linia obrony na wejściu do handlera, niezależna od tego, jak rdzeń WordPressa dopasował trasę: ta sama decyzja
        // co w bramce (trasa z tabeli ROUTES prowadząca do tego handlera, urządzenie „komputer”, sesja tam, gdzie jest wymagana).
        $spec=self::spec(self::rel($req),$req->get_method());
        if(!$spec||$spec[1]!==$fn||MGOMS_Orders_Api_Mobile::kind($d)!=='komputer')return self::err('nie_ma',404);
        if($spec[2]&&!is_array(self::$sess))return self::no_session();
        self::$dev_id=preg_replace('/[^a-f0-9]/','',(string)$d['id']);
        MGOMS_Orders_Api_Mobile::lang(MGOMS_Orders_Api_Mobile::request_lang($req));
        $switched=false;
        try{
            $loc=MGOMS_Orders_Api_Mobile::LOCALES[MGOMS_Orders_Api_Mobile::lang()]??'';
            $switched=$loc!==''&&function_exists('switch_to_locale')&&$loc!==get_locale()?switch_to_locale($loc):false;
            $out=self::$fn($req,$d);
        }catch(Throwable $e){
            if(defined('WP_DEBUG')&&WP_DEBUG&&function_exists('error_log'))error_log('MG OMS Desktop: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG
            $out=self::err('blad',500);
        }finally{
            if($switched)restore_previous_locale();
            MGOMS_Orders_Api_Mobile::lang('');
            self::$dev_id='';
        }
        if($out instanceof WP_REST_Response)return $out;
        return new WP_REST_Response(['api'=>MGOMS_Orders_Api_Mobile::API]+$out,200);
    }
    private static function body($req){
        $b=$req->get_json_params();
        return is_array($b)?$b:[];
    }

    /* ----- Logowanie ----- */

    /** Lista kont do kafelków (tylko w trybie „lista”, bez kont ukrytych i wyłączonych, tylko konta dozwolone na tym komputerze). */
    private static function login_list($req,$d){
        unset($req);
        $set=self::settings();
        $list=[];
        if($set['tryb']==='lista')foreach(self::accounts_list() as $uid=>$x){
            $a=$x['acc'];
            if(!empty($a['wyl'])||!empty($a['ukryte'])||!self::allowed_on($a,$d['id']))continue;
            $list[]=['id'=>$uid,'nazwa'=>self::txt($x['user']->display_name,60),'profil'=>$a['profil'],'baza'=>self::profile_base($a['profil'])];
        }
        return ['tryb'=>$set['tryb'],'konta'=>$list,'bezczynnosc'=>$set['bezczynnosc']];
    }
    /** Konta aplikacji (najwyżej 200), alfabetycznie. */
    public static function accounts_list(){
        $out=[];
        foreach(get_users(['meta_key'=>self::META,'number'=>self::MAX_ACCOUNTS,'orderby'=>'display_name','order'=>'ASC']) as $u){ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- lista kont łącznika (najwyżej 200)
            $a=self::acc($u);
            if($a)$out[(int)$u->ID]=['user'=>$u,'acc'=>$a];
        }
        return $out;
    }
    /** Sprawdzenie danych logowania (hasło albo karta z PIN-em) z licznikami prób: [użytkownik, konto] albo odpowiedź błędu. */
    private static function credentials($req,$d){
        $b=self::body($req);
        $pass=is_string($b['haslo']??null)?$b['haslo']:'';
        $user=null;
        $name='';
        $card=false;
        if(is_string($b['karta']??null)){
            // Karta pracownika: tylko z PIN-em (sama karta nie loguje); te same liczniki i ta sama odpowiedź co przy haśle.
            $card=true;
            $pass=is_string($b['pin']??null)?$b['pin']:'';
            if(!preg_match('/^\d{4,6}\z/',$pass)||strlen($b['karta'])>40)return self::err('zle_parametry',400);
            $code=strtoupper(trim($b['karta']));
            $name='karta:'.hash('sha256',$code);
            $user=self::user_by_card($code);
        }
        // W trybie „wpisz nazwę” tylko nazwa logowania (identyfikator z listy nie działa: nie da się sprawdzać kont po numerach).
        elseif(isset($b['konto'])&&is_numeric($b['konto'])){$name='#'.(int)$b['konto'];if(self::settings()['tryb']==='lista')$user=get_userdata((int)$b['konto']);}
        elseif(is_string($b['login']??null)&&$b['login']!==''&&strlen($b['login'])<=60){$name=strtolower(sanitize_user($b['login'],true));$user=get_user_by('login',sanitize_user($b['login'],true));}
        if($pass===''||strlen($pass)>200||$name==='')return self::err('zle_parametry',400);
        $dev=preg_replace('/[^a-f0-9]/','',(string)$d['id']);
        // 1.6.10: konto i to, czy może się logować na tym komputerze, ustalamy PRZED licznikami: licznik ponad komputerami liczy dla konta
        // tylko te próby, w których naprawdę porównujemy hasło albo PIN.
        $a=$user?self::acc($user):null;
        $ok_acc=$a&&empty($a['wyl'])&&self::allowed_on($a,$d['id']);
        // Te same liczniki dla znanej i nieznanej nazwy (odpowiedź nie zdradza, które konta istnieją): 5 prób na nazwę i komputer, 30 na komputer.
        // Osobne przestrzenie nazw („u:” numer użytkownika, „x:” wpisana nazwa): wpisana nazwa „u7” nie trafia w licznik użytkownika nr 7.
        $nk='n'.$dev.md5($user?'u:'.$user->ID:'x:'.$name);
        $dk='d'.$dev;
        // 1.6.10: licznik ponad komputerami, 15 prób w 15 minut. Konto, które może się tu logować: po koncie (hasło, karta
        // i numer z listy razem). Każda inna nazwa (nieznana, konto wyłączone albo bez dostępu do tego komputera): po wpisanej nazwie,
        // więc odpowiedź jest taka sama, a próby z komputerów, na których konto i tak nie działa, nie blokują go tam, gdzie działa.
        $ak='a'.md5($ok_acc?'u:'.$user->ID:'x:'.$name);
        [$hit]=self::tries([$nk=>self::FAILS,$dk=>self::DEVICE_FAILS,$ak=>self::ACCOUNT_FAILS]);
        if($hit!=='')return self::err('limit',429,['za'=>self::BLOCK]);
        // Bez $user_id: sprawdzenie nie przepisuje skrótu przez wp_set_password (hasło do aplikacji nie jest hasłem WordPressa).
        $hash=$card?(string)($a['pin']??''):(string)($a['haslo']??'');
        $good=$ok_acc&&$hash!==''?wp_check_password($pass,$hash,''):(bool)wp_hash_password($pass)&&false; // nieznana nazwa albo konto bez PIN-u: tyle samo pracy
        if(!$good){
            [,$all]=self::tries([]);
            $n_here=(int)($all[$nk]['n']??0);
            $n_acc=(int)($all[$ak]['n']??0);
            $blocked=$n_here>=self::FAILS||(int)($all[$dk]['n']??0)>=self::DEVICE_FAILS||$n_acc>=self::ACCOUNT_FAILS;
            $no_pin=false;
            if($ok_acc){
                self::log('failed',(int)$user->ID,(string)$d['nazwa'],0);
                if($n_here>=self::FAILS)self::log('blocked',(int)$user->ID,(string)$d['nazwa'],0);
                if($n_acc>=self::ACCOUNT_FAILS)self::log('blocked_all',(int)$user->ID,(string)$d['nazwa'],0);
                // 1.6.11: błędne PIN-y liczone z rzędu, bez okna czasu; dziesiąty wyłącza PIN karty (hasło działa dalej, więc to nie blokada konta).
                if($card&&$hash!==''&&self::pin_fails((int)$user->ID,true)>=self::PIN_FAILS){self::pin_off((int)$user->ID,(string)$d['nazwa']);$hash='';}
                // Karta dobrego konta bez PIN-u (nieustawiony albo wyłączony): osobny kod, żeby aplikacja podpowiedziała logowanie hasłem.
                // Widzi go tylko ktoś z prawdziwym kodem karty (80 bitów), więc nie zdradza kont.
                $no_pin=$card&&$hash==='';
            }
            if($blocked)return self::err('limit',429,['za'=>self::BLOCK]);
            return $no_pin?self::err('karta_bez_pinu',401):self::err('logowanie',401);
        }
        self::tries([],[$nk,$ak],[$dk]);
        self::pin_fails((int)$user->ID,false); // 1.6.11: udane logowanie (hasłem albo kartą) kończy serię błędnych PIN-ów
        return [$user,$a];
    }
    /**
     * „Sprawdź konto” dla samouczka (decyzja właściciela 28.11.2026): te same dane i te same liczniki co logowanie, ale bez sesji, bez wylogowania
     * gdzie indziej i bez danych sklepu; odpowiedź to sam profil. Wpis w dzienniku logowań.
     */
    private static function check($req,$d){
        $r=self::credentials($req,$d);
        if($r instanceof WP_REST_Response)return $r;
        [$user,$a]=$r;
        self::log('check',(int)$user->ID,(string)$d['nazwa'],0);
        return ['profil'=>$a['profil'],'profil_nazwa'=>self::profile_name($a['profil']),'baza'=>self::profile_base($a['profil'])];
    }
    private static function login($req,$d){
        $r=self::credentials($req,$d);
        if($r instanceof WP_REST_Response)return $r;
        [$user,$a]=$r;
        $uid=(int)$user->ID;
        $sid=bin2hex(random_bytes(6));
        $secret=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
        $now=time();
        $v=(int)($a['v']??0);
        $one=self::settings()['jedno'];
        $where=self::txt($d['nazwa'],60);
        $ended=0;
        $taken=[];
        $done=self::sessions_mutate(static function(&$all)use($sid,$secret,$uid,$d,$now,$v,$one,$where,&$ended,&$taken){
            $ended=0;
            $taken=[];
            foreach($all as $id=>$s){
                if(isset($s['gdzie'])&&(string)($s['k']??'')===(string)$d['id']){unset($all[$id]);continue;}
                if(isset($s['gdzie']))continue;
                if((string)($s['k']??'')===(string)$d['id']){if((int)($s['u']??0)!==$uid)$taken[]=(int)$s['u'];unset($all[$id]);} // jedna sesja na komputer
                elseif($one&&(int)($s['u']??0)===$uid){
                    // Jedno logowanie na konto (decyzja właściciela 28.11.2026): sesja na innym komputerze kończy się, zostaje ślad z nazwą tego komputera.
                    $all[$id]=['h'=>(string)$s['h'],'u'=>$uid,'k'=>(string)$s['k'],'t'=>$now,'gdzie'=>$where];
                    $ended++;
                }
            }
            $all[$sid]=['h'=>hash('sha256',$secret),'u'=>$uid,'k'=>(string)$d['id'],'v'=>$v,'t'=>$now,'w'=>$now];
            return true;
        });
        if(!$done)return self::err('blad',500);
        if($ended)self::log('elsewhere',$uid,$where,0);
        foreach($taken as $tu)self::work(['rodzaj'=>'logowanie','akcja'=>'logout','konto'=>$tu,'komputer'=>$where,'szczegol'=>'przejecie']);
        $a['ost']=$now;
        update_user_meta($uid,self::META_OST,$now);
        $b=self::body($req);
        self::work(['rodzaj'=>'logowanie','akcja'=>'login','konto'=>$uid,'komputer'=>$where,'szczegol'=>is_string($b['karta']??null)?'karta':(isset($b['konto'])?'lista':'nazwa')]);
        self::$sess=['sid'=>$sid,'u'=>$uid,'user'=>$user,'acc'=>$a,'prawa'=>self::rights($a,$user,$d)];
        self::$sess_checked=true;
        return ['sesja'=>'mgs1_'.$sid.'_'.$secret,'wygasa'=>gmdate('c',$now+self::TTL),'bezczynnosc'=>self::settings()['bezczynnosc'],'konto'=>self::me_out(),'ustawienia'=>self::account_settings($a)];
    }
    private static function logout($req,$d){
        $sid=self::$sess['sid'];
        $uid=self::$sess['u'];
        self::sessions_mutate(static function(&$all)use($sid){unset($all[$sid]);return true;});
        $b=self::body($req);
        $why=is_string($b['powod']??null)&&in_array($b['powod'],['sam','bezczynnosc','zamkniecie'],true)?$b['powod']:'sam';
        self::work(['rodzaj'=>'logowanie','akcja'=>'logout','konto'=>$uid,'komputer'=>(string)$d['nazwa'],'szczegol'=>$why]);
        return ['wylogowano'=>true];
    }
    private static function me_out(){
        $s=self::$sess;
        return ['id'=>$s['u'],'nazwa'=>self::txt($s['user']->display_name,60),'profil'=>$s['acc']['profil'],'profil_nazwa'=>self::profile_name($s['acc']['profil']),'baza'=>self::profile_base($s['acc']['profil']),'prawa'=>$s['prawa'],
            'karta'=>!empty($s['acc']['karta']),'pin'=>(string)($s['acc']['pin']??'')!=='','aktywnosc_zapisywana'=>self::settings()['aktywnosc'],
            // 1.6.8: kiedy konto dodano do MG OMS Center (podpięte konto WordPressa: data podpięcia), na staż pracy; null przy kontach bez tej daty.
            'dodano'=>!empty($s['acc']['dodano'])?gmdate('c',(int)$s['acc']['dodano']):null];
    }
    private static function me($req,$d){ unset($req,$d); return ['konto'=>self::me_out(),'ustawienia'=>self::account_settings(self::$sess['acc'])]; }
    private static function account_settings($a){
        $preset=self::profiles()[$a['profil']]['ustawienia'];
        return self::clean_settings(is_array($a['ust']??null)?$a['ust']:[],$preset);
    }
    private static function settings_get($req,$d){ unset($req,$d); return ['ustawienia'=>self::account_settings(self::$sess['acc'])]; }
    private static function settings_set($req,$d){
        unset($d);
        $b=self::body($req);
        if(!is_array($b['ustawienia']??null))return self::err('zle_parametry',400);
        $a=self::acc(self::$sess['u']);
        if(!$a)return self::err('sesja',401);
        $a['ust']=self::clean_settings($b['ustawienia'],self::account_settings($a));
        self::save_ust(self::$sess['u'],$a['ust']);
        return ['ustawienia'=>$a['ust']];
    }
    /** PIN do karty ustawia pracownik zalogowany hasłem (albo kartą i starym PIN-em): 4–6 cyfr, bez samych tych samych cyfr i prostych ciągów. */
    private static function pin_set($req,$d){
        unset($d);
        $b=self::body($req);
        $pin=is_string($b['pin']??null)?$b['pin']:'';
        if(!preg_match('/^\d{4,6}\z/',$pin)||count(array_unique(str_split($pin)))===1||strpos('01234567890',$pin)!==false||strpos('09876543210',$pin)!==false)return self::err('zle_parametry',400);
        update_user_meta(self::$sess['u'],self::META_PIN,wp_hash_password($pin));
        self::pin_fails(self::$sess['u'],false);
        self::log('pin',self::$sess['u'],'',0);
        return ['pin'=>true];
    }
    private static function settings_reset($req,$d){
        unset($req,$d);
        $a=self::acc(self::$sess['u']);
        if(!$a)return self::err('sesja',401);
        $forma=$a['ust']['forma']??null;
        $ach=$a['ust']['osiagniecia']??null;
        $a['ust']=self::profiles()[$a['profil']]['ustawienia'];
        if(is_string($forma))$a['ust']['forma']=$forma; // forma zwracania się to dane osoby, nie wygląd: zostaje
        if(is_array($ach))$a['ust']['osiagniecia']=$ach; // 1.6.8: zdobyte osiągnięcia zostają
        self::save_ust(self::$sess['u'],$a['ust']);
        return ['ustawienia'=>$a['ust']];
    }

    /* ----- Pakowanie (MG Zamówienia, klucz desktop → pakowanie) ----- */

    /** Funkcja `desktop.pakowanie.<klucz>` modułu (pierwszy moduł, który ją daje) albo null. */
    private static function packing_cb($key){
        foreach(MGOMS_Orders_Api_Mobile::modules() as $m){
            $p=is_array($m['desktop']??null)&&is_array($m['desktop']['pakowanie']??null)?$m['desktop']['pakowanie']:null;
            if($p&&isset($p[$key])&&is_callable($p[$key]))return $p[$key];
        }
        return null;
    }
    /** Uprawnienia na czas wywołania modułu: konto pracownika dostaje to, na co pozwala profil; „zespół” = kierownik sklepu dla MG Zamówień. */
    public static function caps($allcaps,$caps,$args,$user){
        unset($caps,$args);
        if(!self::$as||!is_object($user)||(int)$user->ID!==self::$as['u'])return $allcaps;
        foreach(self::$as['grant'] as $c)$allcaps[$c]=true;
        foreach(self::$as['deny'] as $c)$allcaps[$c]=false;
        return $allcaps;
    }
    private static function as_account($fn,$own=false,$write=false){
        $s=self::$sess;
        // „Zespół” (odczyt: pakowanie wszystkich) i „przejmowanie” (zapis) to dla MG Zamówień kierownik sklepu (manage_woocommerce).
        // Przy zapisie (trasy POST pakowania) kierownikiem sklepu jest tylko konto z prawem „przejmowanie”; „zespół” to sam odczyt.
        $team=!$own&&($write?self::has('przejmowanie'):(self::has('zespol')||self::has('przejmowanie')));
        $grant=[];
        if(self::is_worker($s['user'])){
            if(self::has('pakowanie')||self::has('zespol'))$grant[]='edit_shop_orders';
            if($team)$grant[]='manage_woocommerce';
        }
        self::$as=['u'=>$s['u'],'grant'=>$grant,'deny'=>$team?[]:['manage_woocommerce']];
        $prev=get_current_user_id();
        add_filter('user_has_cap',[__CLASS__,'caps'],999,4);
        wp_set_current_user($s['u']);
        try{
            return $fn();
        }finally{
            wp_set_current_user($prev);
            remove_filter('user_has_cap',[__CLASS__,'caps'],999);
            self::$as=null;
        }
    }
    /** Wspólny początek tras pakowania: komputer z uprawnieniem „pakowanie”, prawo profilu, moduł z funkcją. */
    /**
     * $req (zapis): Idempotency-Key wymagany; ten sam klucz z tą samą trasą i treścią = zapamiętana odpowiedź, z inną = 409 klucz_uzyty.
     * $pre: sprawdzenie łącznika przed wywołaniem modułu (po powtórce), zwraca odpowiedź błędu albo null.
     */
    private static function pack_call($key,$args,$req=null,$pre=null){
        if(!self::has('pakowanie'))return self::err('poza_zakresem',403);
        $cb=self::packing_cb($key);
        if(!$cb)return self::err('nie_ma',404);
        if($req instanceof WP_REST_Request){
            $ik=(string)$req->get_header('idempotency_key');
            if(!preg_match('/^[A-Za-z0-9_-]{8,64}\z/',$ik))return self::err('zle_parametry',400);
            $prev=get_transient(self::idem_key($ik));
            if(is_array($prev))return ($prev[2]??'')===self::fingerprint($req)?new WP_REST_Response($prev[1],(int)$prev[0]):self::err('klucz_uzyty',409);
        }
        if($pre&&($stop=$pre()))return $stop;
        return self::as_account(static fn()=>call_user_func_array($cb,$args),false,$req instanceof WP_REST_Request);
    }
    private static function idem_key($ik){ return 'mgoms_dk_i_'.md5(self::$sess['sid'].'|'.$ik); }
    private static function fingerprint($req){ return md5((string)$req->get_route().'|'.(string)$req->get_body()); }
    private static function remember($req,$resp){
        $ik=(string)$req->get_header('idempotency_key');
        if($resp instanceof WP_REST_Response)$pair=[$resp->get_status(),$resp->get_data()];
        else $pair=[200,['api'=>MGOMS_Orders_Api_Mobile::API]+$resp];
        // Duża odpowiedź (wynik modułu) nie trafia do bazy w całości: powtórka dostaje to samo bez treści wyniku (najwyżej 16 KB).
        if(strlen((string)wp_json_encode($pair[1]))>16384&&is_array($pair[1]))$pair[1]=array_diff_key($pair[1],['wynik'=>1,'podglad'=>1,'stan'=>1])+['powtorka'=>true];
        $pair[]=self::fingerprint($req);
        set_transient(self::idem_key($ik),$pair,10*MINUTE_IN_SECONDS);
        return $resp;
    }
    /** Znacznik „pakuje” zamówienia z danych modułu (jako to konto) albo WP_Error. */
    private static function lock_of($id){
        $cb=self::packing_cb('zamowienie');
        if(!$cb)return new WP_Error('mgoms_orders_bad_order','');
        $p=self::as_account(static fn()=>call_user_func($cb,$id));
        return is_wp_error($p)?$p:(is_array($p)?($p['lock']??null):null);
    }
    /** Błąd MG Zamówień jako odpowiedź: kod bez prefiksu i tekst modułu (bez HTML). */
    private static function pack_error($e){
        $code=preg_replace('/^mgoms_orders_(pack_)?/','',(string)$e->get_error_code());
        $status=['locked'=>409,'changed'=>409,'twice'=>409,'busy'=>409,'take'=>403,'forbidden'=>403,'not_mine'=>409,'none'=>404,'bad_order'=>404,'not_found'=>404];
        $data=$e->get_error_data();
        $extra=['blad'=>(string)$code,'tekst'=>self::txt($e->get_error_message(),300)];
        if(is_array($data)&&is_array($data['lock']??null))$extra['pakuje']=self::lock_out($data['lock']);
        return self::err('pakowanie',$status[$code]??400,$extra);
    }
    private static function lock_out($l){
        if(!is_array($l))return null;
        return ['nazwa'=>self::txt($l['name']??'',60),'stanowisko'=>self::txt($l['station']??'',60),'od'=>!empty($l['since'])?gmdate('c',(int)$l['since']):null,'moje'=>!empty($l['mine'])];
    }
    /** 1.6.8: większe zdjęcie pozycji (medium_large) z produktu pozycji zamówienia albo null. */
    private static function item_photo($o,$item_id){
        if(!$o instanceof WC_Order||$item_id<1)return null;
        $it=$o->get_item($item_id);
        $p=$it&&is_callable([$it,'get_product'])?$it->get_product():null;
        return MGOMS_Orders_Api_Mobile::product_image($p,'medium_large');
    }
    /** 1.6.8: zakres tego komputera dla zalogowanego konta (jak w zwykłych trasach): zakres komputera ∩ prawa profilu. */
    private static function scope_now(){
        $d=MGOMS_Orders_Api_Mobile::device();
        $s=is_array($d)?MGOMS_Orders_Api_Mobile::effective(MGOMS_Orders_Api_Mobile::scope($d),(int)$d['user']):[];
        $n=is_array($s)&&$s?self::narrow($s,''):[];
        return is_array($n)&&isset($n['moduly'])?$n:['moduly'=>[],'dane_kupujacych'=>false,'dane_wysylki'=>false];
    }
    private static function image($u){
        $u=MGOMS_Orders_Api_Mobile::link(is_string($u)?$u:'');
        return $u!==''?$u:null;
    }
    private static function buyer($order){
        if(!self::has('dane_kupujacych')||!$order instanceof WC_Order)return null;
        $name=trim($order->get_formatted_billing_full_name());
        if($name==='')$name=trim($order->get_billing_company());
        $city=trim($order->get_shipping_city()!==''?$order->get_shipping_city():$order->get_billing_city());
        return ['nazwa'=>self::txt($name,80),'miasto'=>self::txt($city,60)];
    }
    /** Zamówienie do pakowania: wybrane pola z danych MG Zamówień (bez e-maila, telefonu, adresu, notatek i odnośników). */
    private static function order_out($p){
        if(!is_array($p))return null;
        $o=function_exists('wc_get_order')?wc_get_order((int)($p['id']??0)):null;
        $items=[];
        foreach(array_slice((array)($p['items']??[]),0,200) as $i){
            if(!is_array($i))continue;
            $items[]=['id'=>(int)($i['item_id']??0),'nazwa'=>self::txt($i['name']??'',200),'sku'=>self::txt($i['sku']??'',80),'ean'=>self::txt($i['ean']??'',20),
                'lokalizacja'=>self::txt($i['location']??'',40),'ilosc'=>(float)($i['qty']??0),'zamowione'=>(float)($i['ordered']??($i['qty']??0)),'miniatura'=>self::image($i['image']??''),
                'zdjecie'=>self::item_photo($o,(int)($i['item_id']??0)),'wirtualny'=>!empty($i['virtual']),
                'kody'=>array_values(array_map(static fn($c)=>self::txt($c,80),array_slice(array_filter((array)($i['codes']??[]),'is_scalar'),0,20)))];
        }
        $methods=[];
        foreach(array_slice((array)($p['methods']??[]),0,5) as $m)$methods[]=self::txt(is_array($m)?($m['name']??($m['title']??'')):$m,80);
        $h=is_array($p['packed']??null)?$p['packed']:null;
        return ['id'=>(int)($p['id']??0),'numer'=>self::txt($p['number']??'',40),'stan'=>sanitize_key((string)($p['status']??'')),'stan_nazwa'=>self::txt($p['status_label']??'',60),
            'data'=>self::txt($p['date']??'',40),'zrodlo'=>self::txt($p['source_label']??'',60),'kupujacy'=>self::buyer($o),'wysylka'=>array_values(array_filter($methods,'strlen')),
            // 1.6.8: kanał (plakietka z kontem i znacznikami), „wyślij do”, metoda płatności, pobranie, punkt odbioru (tylko przy „Dane do wysyłki”).
            'kanal'=>$o instanceof WC_Order?MGOMS_Orders_Api_Mobile::order_channel_for($o,self::scope_now()):null,
            'wyslij_do'=>$o instanceof WC_Order&&($by=MGOMS_Orders_Api_Mobile::ship_by($o))?wp_date(DATE_ATOM,$by):null,
            'platnosc'=>$o instanceof WC_Order?self::txt($o->get_payment_method_title(),80):'','pobranie'=>$o instanceof WC_Order&&MGOMS_Orders_Api_Mobile::is_cod($o),
            'punkt_odbioru'=>self::has('dane_wysylki')&&$o instanceof WC_Order?MGOMS_Orders_Api_Mobile::pickup_point($o):null,
            'oplacone'=>!empty($p['paid']),'uwaga_kupujacego'=>self::has('dane_wysylki')?MGOMS_Orders_Api_Mobile::note_text($p['note']??'',500,!self::has('kwoty')):null,'adres_dostawy'=>self::has('dane_wysylki')?MGOMS_Orders_Api_Mobile::shipping_address($o):null,'zalegle'=>!empty($p['overdue']),
            'wartosc'=>self::has('kwoty')&&$o instanceof WC_Order?MGOMS_Orders_Api_Mobile::amount($o->get_total(),['kwoty'=>true],(string)$o->get_currency()):null,
            'pozycje'=>$items,'pakuje'=>self::lock_out($p['lock']??null),
            'spakowano'=>$h?['kto'=>self::txt($h['user']??'',60),'kiedy'=>!empty($h['time'])?gmdate('c',(int)$h['time']):null,'sekundy'=>isset($h['seconds'])?(int)$h['seconds']:null,'stanowisko'=>self::txt($h['station']??'',60),
                'pozycje'=>(float)($h['items']??0),'zeskanowane'=>(float)($h['scanned']??0),'recznie'=>(float)($h['manual']??0),'wpisane'=>(float)($h['entered']??0),'bez_wysylki'=>(float)($h['auto']??0)]:null,
            'polecenia'=>array_values(array_filter(array_map('strval',(array)($p['commands']??[])),static fn($c)=>(bool)preg_match('/^MGOMS-[A-Z]{1,20}\z/',$c)))];
    }
    private static function pack_result($res,$fn){
        if(is_wp_error($res))return self::pack_error($res);
        if($res instanceof WP_REST_Response)return $res;
        return $fn($res);
    }
    private static function filters($req){
        $f=[];
        foreach(['wysylka'=>'shipping','platnosc'=>'payment','kraj'=>'country','kanal'=>'channel'] as $pl=>$en){
            $v=MGOMS_Orders_Api_Mobile::param($req,$pl);
            if($v===false)return null;
            if($v!==null&&$v!=='')$f[$en]=sanitize_text_field($v);
        }
        return $f;
    }
    private static function p_queue($req,$d){
        unset($d);
        $f=self::filters($req);
        if($f===null)return self::err('zle_parametry',400);
        return self::pack_result(self::pack_call('kolejka',[$f]),static function($rows)use($f){
            $out=[];
            $rows=array_slice(is_array($rows)?$rows:[],0,100);
            // 1.6.8: kanał w wierszu kolejki; zamówienia wczytane jednym zapytaniem (meta potrzebna kanałowi przychodzi razem z nimi).
            $ids=array_values(array_filter(array_map(static fn($r)=>is_array($r)?(int)($r['id']??0):0,$rows)));
            $orders=[];
            if($ids)foreach((array)wc_get_orders(['type'=>'shop_order','post__in'=>$ids,'limit'=>count($ids),'orderby'=>'none']) as $x)if($x instanceof WC_Order)$orders[(int)$x->get_id()]=$x;
            $sc=self::scope_now();
            foreach($rows as $r){
                if(!is_array($r))continue;
                $oc=$orders[(int)$r['id']]??null;
                $o=self::has('dane_kupujacych')?$oc:null;
                $out[]=['id'=>(int)$r['id'],'numer'=>self::txt($r['number']??'',40),'kupujacy'=>self::buyer($o),'data'=>self::txt($r['date']??'',40),'zalegle'=>!empty($r['overdue']),
                    'wysylka'=>self::txt($r['shipping']??'',80),'pozycje'=>(int)($r['items']??0),'pakuje'=>self::lock_out($r['lock']??null),'spakowane'=>!empty($r['packed']),
                    'wyslij_do'=>is_string($r['ship_by']??null)&&$r['ship_by']!==''?self::txt($r['ship_by'],40):null,'kanal'=>$oc?MGOMS_Orders_Api_Mobile::order_channel_for($oc,$sc):null];
            }
            // 1.6.6: liczba całej kolejki z tymi samymi filtrami (MG Zamówienia, desktop.pakowanie.razem); bez funkcji: długość listy.
            $cb=self::packing_cb('razem');
            $n=$cb?self::as_account(static fn()=>call_user_func($cb,$f)):null;
            return ['zamowienia'=>$out,'razem'=>is_numeric($n)?max(count($out),(int)$n):count($out)];
        });
    }
    private static function p_next($req,$d){
        $b=self::body($req);
        $f=[];
        foreach(['wysylka'=>'shipping','platnosc'=>'payment','kraj'=>'country','kanal'=>'channel'] as $pl=>$en)if(is_string($b[$pl]??null)&&$b[$pl]!=='')$f[$en]=sanitize_text_field($b[$pl]);
        $r=self::pack_call('nastepne',[$f,(string)$d['nazwa']],$req);
        if($r instanceof WP_REST_Response)return $r;
        return self::remember($req,self::pack_result($r,static fn($p)=>['zamowienie'=>self::order_out($p)]));
    }
    private static function p_order($req,$d){
        unset($d);
        $id=(int)MGOMS_Orders_Api_Mobile::url_id($req);
        return self::pack_result(self::pack_call('zamowienie',[$id]),static fn($p)=>['zamowienie'=>self::order_out($p)]);
    }
    private static function p_find($req,$d){
        $kod=MGOMS_Orders_Api_Mobile::param($req,'kod');
        if(!is_string($kod)||trim($kod)===''||strlen($kod)>100)return self::err('zle_parametry',400);
        if(!MGOMS_Orders_Api_Mobile::throttle($d,'q',60))return self::err('limit',429);
        return self::pack_result(self::pack_call('znajdz',[trim($kod)]),static fn($p)=>['zamowienie'=>self::order_out($p)]);
    }
    private static function id_from($b){ return isset($b['id'])&&is_numeric($b['id'])&&(int)$b['id']>0?(int)$b['id']:0; }
    private static function p_start($req,$d){
        $b=self::body($req);
        $id=self::id_from($b);
        if(!$id)return self::err('zle_parametry',400);
        $take=!empty($b['przejmij']);
        if($take&&!self::has('przejmowanie'))return self::err('poza_zakresem',403);
        $r=self::pack_call('zacznij',[$id,(string)$d['nazwa'],$take],$req);
        if($r instanceof WP_REST_Response)return $r;
        if($take&&is_array($r))self::work(['rodzaj'=>'zmiana','akcja'=>'przejecie','konto'=>self::$sess['u'],'komputer'=>(string)$d['nazwa'],'modul'=>'zamowienia','prawo'=>'przejmowanie','opis'=>sprintf(self::x('Took over the packing of order %s'),self::txt($r['number']??$id,40))]);
        return self::remember($req,self::pack_result($r,static fn($p)=>['zamowienie'=>self::order_out($p)]));
    }
    private static function p_touch($req,$d){
        unset($d);
        $id=self::id_from(self::body($req));
        if(!$id)return self::err('zle_parametry',400);
        $r=self::pack_call('dotknij',[$id],$req);
        if($r instanceof WP_REST_Response)return $r;
        return self::remember($req,self::pack_result($r,static fn()=>['ok'=>true]));
    }
    private static function p_stop($req,$d){
        unset($d);
        $id=self::id_from(self::body($req));
        if(!$id)return self::err('zle_parametry',400);
        // Cudze pakowanie przerywa tylko prawo „zespół” (sprawdzane tutaj, nie tylko uprawnieniem w module).
        $r=self::pack_call('przerwij',[$id],$req,static function()use($id){
            $l=self::lock_of($id);
            if(is_wp_error($l))return self::pack_error($l);
            return is_array($l)&&empty($l['mine'])&&!self::has('przejmowanie')?self::err('poza_zakresem',403):null;
        });
        if($r instanceof WP_REST_Response)return $r;
        return self::remember($req,self::pack_result($r,static fn()=>['ok'=>true]));
    }
    private static function p_done($req,$d){
        $b=self::body($req);
        $id=self::id_from($b);
        if(!$id||!is_array($b['ilosci']??null)||count($b['ilosci'])>200)return self::err('zle_parametry',400);
        $counts=[];
        foreach($b['ilosci'] as $item=>$c){
            if(!is_numeric($item)||!is_array($c))return self::err('zle_parametry',400);
            $counts[(int)$item]=['scanned'=>max(0,(float)($c['zeskanowane']??0)),'manual'=>max(0,(float)($c['recznie']??0)),'entered'=>max(0,(float)($c['wpisane']??0))];
        }
        $status=is_string($b['stan']??null)?sanitize_key($b['stan']):'';
        $expect=is_string($b['oczekiwany_stan']??null)?sanitize_key($b['oczekiwany_stan']):'';
        // 1.5.0: pomyłki przy skanie (MG Zamówienia zapisują je przy pakowaniu; starsza wersja modułu pomija dodatkowy argument).
        $errors=isset($b['bledy'])&&is_numeric($b['bledy'])?max(0,min(10000,(int)$b['bledy'])):0;
        // Zakończyć można tylko zamówienie czekające na pakowanie i pakowane teraz przez to konto; stan po pakowaniu bez anulowania, zwrotu i płatności.
        $r=self::pack_call('zakoncz',[$id,$counts,$status,$expect,(string)$d['nazwa'],$errors],$req,static function()use($id,$status){
            if($status!==''&&(!self::status_ok($status)))return self::err('zle_parametry',400);
            $o=wc_get_order($id);
            if(!$o instanceof WC_Order)return self::err('pakowanie',404,['blad'=>'bad_order','tekst'=>self::x('Order not found.')]);
            if(!in_array($o->get_status(),self::pack_statuses(),true))return self::err('pakowanie',409,['blad'=>'not_waiting','tekst'=>self::x('This order is not waiting to be packed.')]);
            $l=self::lock_of($id);
            if(is_wp_error($l))return self::pack_error($l);
            if(!is_array($l)||empty($l['mine']))return self::err('pakowanie',409,['blad'=>'not_mine','tekst'=>self::x('Start packing this order first.')]+(is_array($l)?['pakuje'=>self::lock_out($l)]:[]));
            return null;
        });
        if($r instanceof WP_REST_Response)return $r;
        $dn=(string)$d['nazwa'];
        if(!is_wp_error($r))self::day_cache_clear(self::$sess['u']); // 1.6.3: także gdy moduł nie ma haka mgoms_orders_packed
        return self::remember($req,self::pack_result($r,static function($x)use($dn){
            $o=wc_get_order((int)($x['id']??0));
            self::work(['rodzaj'=>'zmiana','akcja'=>'pakowanie','konto'=>self::$sess['u'],'komputer'=>$dn,'modul'=>'zamowienia','prawo'=>'pakowanie','opis'=>sprintf(self::x('Packed order %s'),self::txt($x['number']??'',40))]);
            return ['spakowano'=>['id'=>(int)($x['id']??0),'numer'=>self::txt($x['number']??'',40),'pozycje'=>(float)($x['items']??0),'zeskanowane'=>(float)($x['scanned']??0),
                'recznie'=>(float)($x['manual']??0),'wpisane'=>(float)($x['entered']??0),'bez_wysylki'=>(float)($x['auto']??0),'sekundy'=>isset($x['seconds'])?(int)$x['seconds']:null,
                'stan'=>$o instanceof WC_Order?$o->get_status():null,'ostrzezenie'=>self::txt($x['warning']??'',300)]];
        }));
    }
    private static function status_ok($slug){
        $known=function_exists('wc_get_order_statuses')?array_map(static fn($s)=>substr((string)$s,3),array_keys(wc_get_order_statuses())):[];
        return in_array($slug,$known,true)&&!in_array($slug,self::NO_PACK_STATUS,true);
    }
    private static function p_statuses($req,$d){
        unset($d);
        $od=MGOMS_Orders_Api_Mobile::param($req,'od');
        if($od===false)return self::err('zle_parametry',400);
        return self::pack_result(self::pack_call('statusy',[$od!==null&&$od!==''?sanitize_key($od):'processing']),static function($list){
            $out=[];
            foreach(is_array($list)?$list:[] as $slug=>$x){
                if(!is_array($x)||!self::status_ok(sanitize_key((string)$slug)))continue;
                $mails=[];
                foreach(array_slice((array)($x['emails']??[]),0,10) as $m)$mails[]=self::txt(is_array($m)?($m['title']??($m['name']??'')):$m,120);
                $out[]=['stan'=>sanitize_key((string)$slug),'nazwa'=>self::txt($x['label']??'',60),'emaile'=>array_values(array_filter($mails,'strlen'))];
            }
            // 1.6.6: domyślny stan po spakowaniu z ustawienia sklepu w MG Zamówieniach (desktop.pakowanie.domyslny); null bez tej funkcji.
            $cb=self::packing_cb('domyslny');
            $def=$cb?self::as_account(static fn()=>call_user_func($cb)):null;
            $def=is_string($def)&&self::status_ok(sanitize_key($def))?sanitize_key($def):null;
            return ['statusy'=>$out,'domyslny'=>$def];
        });
    }
    private static function p_day($req,$d){
        unset($d);
        $date=MGOMS_Orders_Api_Mobile::param($req,'data');
        if($date===false||($date!==null&&$date!==''&&!preg_match('/^\d{4}-\d{2}-\d{2}\z/',$date)))return self::err('zle_parametry',400);
        return self::pack_result(self::pack_call('dzien',[(string)$date]),static fn($x)=>['dzien'=>self::day_out($x)]);
    }
    private static function day_out($x){
        $x=is_array($x)?$x:[];
        $people=[];
        // 1.6.2: konto i suma paczek osoby od początku (MG Zamówienia, desktop.pakowanie.suma); cudze sumy tylko z prawem „zespół” albo „przejmowanie”.
        $team=self::has('zespol')||self::has('przejmowanie');
        foreach(array_slice((array)($x['people']??[]),0,100) as $p){
            if(!is_array($p))continue;
            $row=['nazwa'=>self::txt($p['name']??'',60),'zamowienia'=>(int)($p['orders']??0),'sekundy'=>(int)($p['seconds']??0)];
            $uid=(int)($p['user_id']??0);
            if(isset($p['user_id'])){
                $row['konto']=max(0,$uid);
                if($uid>0&&($team||$uid===(int)self::$sess['u'])&&($t=self::pack_total($uid)))$row+=$t;
            }
            $people[]=$row;
        }
        $orders=[];
        foreach(array_slice((array)($x['orders']??[]),0,500) as $o)if(is_array($o))$orders[]=['id'=>(int)($o['id']??0),'numer'=>self::txt($o['number']??'',40),'kto'=>self::txt($o['who']??'',60),'czas'=>self::txt($o['time']??'',40),'sekundy'=>isset($o['seconds'])?(int)$o['seconds']:null,'stanowisko'=>self::txt($o['station']??'',60)];
        return ['data'=>self::txt($x['date']??'',10),'razem'=>(int)($x['total']??count($orders)),'osoby'=>$people,'zamowienia'=>$orders];
    }

    /**
     * Suma paczek konta od początku (1.6.2) z `desktop.pakowanie.suma` modułu (MG Zamówienia: total($user_id) → {user_id, total, complete})
     * jako ['razem'=>int,'razem_pelne'=>bool] albo null (bez modułu, bez klucza, błąd albo brak prawa w module): pole wtedy pomijane.
     */
    private static function pack_total($uid){
        $cb=self::packing_cb('suma');
        if(!$cb)return null;
        $r=self::as_account(static fn()=>call_user_func($cb,(int)$uid));
        if(!is_array($r)||!isset($r['total'])||!is_numeric($r['total'])||(int)($r['user_id']??$uid)!==(int)$uid)return null;
        return ['razem'=>max(0,(int)$r['total']),'razem_pelne'=>!empty($r['complete'])];
    }

    /**
     * 1.6.9: etykieta przesyłki do druku na stanowisku (prośba MG OMS Desktop 0.9.8, przyjęta przez MENADŻERA): łącznik tylko oddaje gotowy PDF
     * z modułu przesyłek przez filtr `mgoms_order_labels( array $etykiety, WC_Order $o, array $args )` → [{numer, przewoznik, format: 'pdf',
     * rozmiar, dane: bajty PDF}]; nic nie kupuje ani nie tworzy. Prawo „pakowanie” i uprawnienie komputera „Dane do wysyłki” (na etykiecie jest
     * adres i telefon); bez nich 403. Kontekst aplikacji ustawiony na czas filtra (moduł może sprawdzić context()). Najwyżej 2 MB razem.
     */
    private static function p_label($req,$d){
        if(!self::has('pakowanie')||!self::has('dane_wysylki'))return self::err('poza_zakresem',403);
        $roz=MGOMS_Orders_Api_Mobile::param($req,'rozmiar');
        if($roz===false||($roz!==null&&$roz!==''&&!in_array($roz,['A6','A4','10x15'],true)))return self::err('zle_parametry',400);
        $o=wc_get_order((int)MGOMS_Orders_Api_Mobile::url_id($req));
        if(!$o instanceof WC_Order||$o->get_type()!=='shop_order')return self::err('nie_ma',404);
        $args=['rozmiar'=>$roz?:'10x15'];
        self::$ctx=self::ctx_of($d,'pakowanie.etykieta');
        try{
            $raw=self::as_account(static function()use($o,$args){try{return apply_filters('mgoms_order_labels',[],$o,$args);}catch(Throwable $e){return [];}});
        }finally{self::$ctx=null;}
        $out=[];$size=0;
        foreach(array_slice(is_array($raw)?$raw:[],0,10) as $l){
            $pdf=is_array($l)&&is_string($l['dane']??null)?$l['dane']:'';
            if(strncmp($pdf,'%PDF',4)!==0||($size+=strlen($pdf))>2*MB_IN_BYTES)continue;
            $r=in_array($l['rozmiar']??'',['A6','A4','10x15'],true)?$l['rozmiar']:$args['rozmiar'];
            $out[]=['numer'=>self::txt($l['numer']??'',60),'przewoznik'=>self::txt($l['przewoznik']??'',60),'format'=>'pdf','rozmiar'=>$r,'dane'=>base64_encode($pdf)];
        }
        if(!$out)return self::err('nie_ma',404);
        return ['etykiety'=>$out];
    }
    /**
     * 1.6.9: karta pracownika (prośba MG OMS Desktop, makiety 10–11): bez `konto` własna (prawo „pakowanie”), cudza z prawem „zespół”.
     * Wyniki pakowania z dnia pakowania MG Zamówień (jak „Moja praca” i panel), suma od początku, kto co pakuje teraz; aktywność dziś tylko
     * przy włączonym zapisie aktywności i z prawem „Aktywność zespołu”. Bez kwot. Statystyki do osiągnięć (paczki dzienne, cechy) później.
     */
    private static function employee_card($req,$d){
        unset($d);
        $k=MGOMS_Orders_Api_Mobile::param($req,'konto');
        if($k===false||($k!==null&&$k!==''&&!ctype_digit($k)))return self::err('zle_parametry',400);
        $uid=$k===null||$k===''?(int)self::$sess['u']:(int)$k;
        $own=$uid===(int)self::$sess['u'];
        if($own?!(self::has('pakowanie')||self::has('zespol')):!self::has('zespol'))return self::err('poza_zakresem',403);
        $u=get_userdata($uid);
        $a=$u?self::acc($u):null;
        if(!$a)return self::err('nie_ma',404);
        $tz=wp_timezone();
        $out=['konto'=>['id'=>$uid,'nazwa'=>self::txt($u->display_name,60),'profil'=>$a['profil'],'profil_nazwa'=>self::profile_name($a['profil']),'dodano'=>!empty($a['dodano'])?gmdate('c',(int)$a['dodano']):null],
            'pakowanie'=>null,'teraz'=>null,'aktywnosc_dzis'=>null];
        $days=self::packing_cb('dzien')?self::team_days(self::days_since((new DateTime('-59 days 00:00',$tz))->getTimestamp()),$own):null;
        if($days!==null){
            $name=self::txt($u->display_name,60);
            $per=[];$secs=0;$cnt=0;$err=0;
            $month=self::days_since((new DateTime('first day of this month 00:00',$tz))->getTimestamp());
            foreach($days as $day=>$list){
                $row=$own&&count($list)===1?reset($list):($list[$name]??null);
                $n=is_array($row)?(int)$row[0]:0;
                $per[$day]=$n;
                if($n&&in_array($day,$month,true)){if((int)$row[1]>0){$secs+=(int)$row[1]*$n;$cnt+=$n;}$err+=(int)($row[2]??0);}
            }
            $sum=static fn($list)=>array_sum(array_intersect_key($per,array_flip($list)));
            $last7=array_slice($per,-7,7,true);
            $out['pakowanie']=['dzis'=>$per[wp_date('Y-m-d')]??0,'tydzien'=>$sum(self::days_since((new DateTime('monday this week',$tz))->getTimestamp())),'miesiac'=>$sum($month),
                'najlepszy_dzien'=>$per?max($per):0,'sredni_czas_sekundy'=>$cnt?(int)round($secs/$cnt):null,'pomylki_miesiac'=>$err,
                'dni'=>array_map(static fn($day,$n)=>['data'=>$day,'ile'=>$n],array_keys($last7),array_values($last7))]+(self::pack_total($uid)?:[]);
            $kcb=self::packing_cb('kolejka');
            $q=$kcb?self::as_account(static fn()=>call_user_func($kcb,[]),$own):null;
            foreach(is_array($q)?$q:[] as $r)if(is_array($r)&&is_array($r['lock']??null)&&(int)($r['lock']['user']??0)===$uid){$out['teraz']=['numer'=>self::txt($r['number']??'',40),'od'=>!empty($r['lock']['since'])?gmdate('c',(int)$r['lock']['since']):null];break;}
        }
        if(self::settings()['aktywnosc']&&self::has('aktywnosc_zespolu')&&get_option('mgoms_center_desktop_db','')===self::DB_VER){
            global $wpdb;
            $r=$wpdb->get_row($wpdb->prepare("SELECT MIN(od) AS od, MAX(ost) AS ost FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto = %d AND dzien = %s",$uid,wp_date('Y-m-d')),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela aktywności
            if(is_array($r)&&(int)$r['od']>0)$out['aktywnosc_dzis']=['pierwsze_logowanie'=>gmdate('c',(int)$r['od']),'ostatnia_aktywnosc'=>(int)$r['ost']>0?gmdate('c',(int)$r['ost']):null];
        }
        return $out;
    }

    /* ----- Ekrany startowe (tylko odczyt) ----- */

    private static function count_orders($args){
        $r=wc_get_orders($args+['limit'=>1,'paginate'=>true,'return'=>'ids']);
        return is_object($r)?(int)$r->total:0;
    }
    private static function pack_statuses(){
        $known=function_exists('wc_get_order_statuses')?array_map(static fn($s)=>substr((string)$s,3),array_keys(wc_get_order_statuses())):['processing'];
        $l=array_values(array_intersect(array_map('sanitize_key',(array)apply_filters('mgoms_orders_pack_statuses',['processing'])),$known)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtr MG Zamówienia (stany do pakowania), tylko odczyt
        return $l?$l:['processing'];
    }
    /** Liczby zamówień (bez kwot): do spakowania, zaległe z wcześniejszych dni, przyszło dziś, wysłane w okresach, najstarsze czekające, średni czas do wysyłki. */
    private static function orders_block(){
        $c=get_transient('mgoms_dk_panel_z');
        if(is_array($c)&&($c['d']??'')===wp_date('Y-m-d'))return $c['v'];
        $tz=wp_timezone();
        $today=(new DateTime('today',$tz))->getTimestamp();
        $week=(new DateTime('monday this week',$tz))->getTimestamp();
        $month=(new DateTime('first day of this month 00:00',$tz))->getTimestamp();
        $now=time();
        $pack=self::pack_statuses();
        $oldest=wc_get_orders(['status'=>$pack,'limit'=>1,'orderby'=>'date','order'=>'ASC','return'=>'objects']);
        $o=is_array($oldest)&&$oldest?$oldest[0]:null;
        $created=$o instanceof WC_Order?$o->get_date_created():null;
        $avg=null;
        $done=wc_get_orders(['status'=>['completed'],'limit'=>300,'date_completed'=>($now-30*DAY_IN_SECONDS).'...'.$now,'return'=>'objects']);
        $sum=0;$n=0;
        foreach(is_array($done)?$done:[] as $x){
            $a=$x->get_date_created();$b=$x->get_date_completed();
            if($a&&$b&&$b->getTimestamp()>=$a->getTimestamp()){$sum+=$b->getTimestamp()-$a->getTimestamp();$n++;}
        }
        if($n)$avg=round($sum/$n/HOUR_IN_SECONDS,1);
        // 1.6.6: „zaległe” i „wysłane” według MG Zamówień (desktop.pakowanie.zalegle i .wyslane), bez nich jak dotąd.
        $late=self::overdue_count($pack,$now);
        $ship=self::shipped_block($today,$week,$month);
        if($ship['sredni']!==null)$avg=$ship['sredni'];
        $v=['do_spakowania'=>self::count_orders(['status'=>$pack]),'zalegle'=>$late??self::count_orders(['status'=>$pack,'date_created'=>'<'.$today]),
            'przyszlo_dzis'=>self::count_orders(['status'=>array_keys(self::real_statuses()),'date_created'=>'>='.$today]),
            'wyslane'=>$ship['wyslane']??['dzis'=>self::count_orders(['status'=>['completed'],'date_completed'=>$today.'...'.$now]),'wczoraj'=>self::count_orders(['status'=>['completed'],'date_completed'=>($today-DAY_IN_SECONDS).'...'.($today-1)]),
                'tydzien'=>self::count_orders(['status'=>['completed'],'date_completed'=>$week.'...'.$now]),'miesiac'=>self::count_orders(['status'=>['completed'],'date_completed'=>$month.'...'.$now])],
            'najstarsze_godziny'=>$created?(int)floor(($now-$created->getTimestamp())/HOUR_IN_SECONDS):null,'sredni_czas_wysylki_godziny'=>$avg];
        set_transient('mgoms_dk_panel_z',['d'=>wp_date('Y-m-d'),'v'=>$v],5*MINUTE_IN_SECONDS);
        return $v;
    }
    /**
     * Liczba zaległych według reguły MG Zamówień (`is_overdue(WC_Order)`, np. „W realizacji” starsze niż 2 dni) albo null bez tej funkcji.
     * Sprawdza zamówienia do spakowania starsze niż doba (krótszy próg moduł i tak nie przyjmuje), najwyżej 1000 najstarszych.
     */
    private static function overdue_count($pack,$now){
        $cb=self::packing_cb('zalegle');
        if(!$cb)return null;
        $n=0;
        foreach((array)wc_get_orders(['status'=>$pack,'date_created'=>'<'.($now-DAY_IN_SECONDS),'limit'=>1000,'orderby'=>'date','order'=>'ASC','return'=>'objects']) as $o){
            if(!$o instanceof WC_Order)continue;
            try{if(call_user_func($cb,$o))$n++;}catch(Throwable $e){return null;}
        }
        return $n;
    }
    /**
     * „Wysłane” według MG Zamówień (`shipped($data)` → {date, total, seconds, orders[{id, seconds}]}: stany wysłania ze sklepu, także własne),
     * dziś, wczoraj, w tym tygodniu i miesiącu, i średni czas wysyłki z 30 dni (godziny). Minione dni zapamiętane (40 dni), dziś liczone na bieżąco.
     * Bez funkcji modułu albo przy błędzie: ['wyslane' => null, 'sredni' => null].
     */
    private static function shipped_block($today,$week,$month){
        $cb=self::packing_cb('wyslane');
        $none=['wyslane'=>null,'sredni'=>null];
        if(!$cb)return $none;
        $tz=wp_timezone();
        $day=static function($ts)use($cb,$tz){
            $d=(new DateTime('@'.$ts))->setTimezone($tz)->format('Y-m-d');
            $past=$d!==wp_date('Y-m-d');
            $key='mgoms_dk_wys_'.$d;
            if($past&&is_array($c=get_transient($key)))return $c;
            $r=self::as_account(static fn()=>call_user_func($cb,$d));
            if(!is_array($r)||!isset($r['total']))return null;
            $secs=[];
            foreach(array_slice((array)($r['orders']??[]),0,500) as $x)if(is_array($x)&&is_int($x['seconds']??null)&&$x['seconds']>=0)$secs[]=$x['seconds'];
            $c=['n'=>max(0,(int)$r['total']),'s'=>$secs];
            if($past)set_transient($key,$c,40*DAY_IN_SECONDS);
            return $c;
        };
        // Dni od północy do północy w strefie sklepu (DateTime, bez dodawania 24 h: doba przy zmianie czasu ma 23 albo 25 godzin).
        $d30=(new DateTime('today',$tz))->modify('-29 days')->getTimestamp();
        $yest=(new DateTime('yesterday',$tz))->getTimestamp();
        $cur=(new DateTime('@'.min($month,$week,$d30)))->setTimezone($tz)->setTime(0,0);
        $days=[];
        for($i=0;$i<62&&$cur->getTimestamp()<=$today;$i++){
            $t=$cur->getTimestamp();
            $x=$day($t);
            if($x===null)return $none;
            $days[$t]=$x;
            $cur->modify('+1 day');
        }
        $sum=static function($a)use($days){$n=0;foreach($days as $t=>$x)if($t>=$a)$n+=$x['n'];return $n;};
        $all=[];
        foreach($days as $t=>$x)if($t>=$d30)$all=array_merge($all,$x['s']);
        return ['wyslane'=>['dzis'=>$days[$today]['n']??0,'wczoraj'=>$days[$yest]['n']??0,'tydzien'=>$sum($week),'miesiac'=>$sum($month)],
            'sredni'=>$all?round(array_sum($all)/count($all)/HOUR_IN_SECONDS,1):null];
    }
    /** Stany zamówień poza szkicami, nieudanymi i anulowanymi (do „przyszło dziś”). */
    private static function real_statuses(){
        $out=[];
        foreach(function_exists('wc_get_order_statuses')?wc_get_order_statuses():[] as $k=>$v){$k=substr((string)$k,3);if(!in_array($k,['checkout-draft','failed','cancelled','trash'],true))$out[$k]=$v;}
        return $out;
    }
    /** Magazyn z WooCommerce: braki blokujące wysyłkę (zamówione, stan poniżej zera), niski stan, produkty bez EAN. */
    private static function stock_block(){
        $c=get_transient('mgoms_dk_panel_m');
        if(is_array($c))return $c;
        global $wpdb;
        $short=[];$blocked=0;
        foreach((array)wc_get_orders(['status'=>self::pack_statuses(),'limit'=>200,'return'=>'objects']) as $o){
            if(!$o instanceof WC_Order)continue;
            $hit=false;
            foreach($o->get_items() as $it){
                $p=is_callable([$it,'get_product'])?$it->get_product():null;
                if($p&&$p->managing_stock()&&(float)$p->get_stock_quantity()<0){$short[$p->get_id()]=true;$hit=true;}
            }
            if($hit)$blocked++;
        }
        $low=null;$noean=null;
        if(!empty($wpdb->wc_product_meta_lookup)){
            $th=max(0,(int)get_option('woocommerce_notify_low_stock_amount',2));
            // 1.6.5: próg z produktu („Niski stan” w zakładce Magazyn produktu, wariant dziedziczy z produktu głównego), jak wc_get_low_stock_amount() i MG Magazyn; brak = próg sklepu.
            $low=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} l JOIN {$wpdb->posts} p ON p.ID=l.product_id LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_low_stock_amount' LEFT JOIN {$wpdb->postmeta} pp ON p.post_parent>0 AND pp.post_id=p.post_parent AND pp.meta_key='_low_stock_amount' WHERE p.post_status='publish' AND l.stock_quantity IS NOT NULL AND l.stock_quantity>0 AND l.stock_quantity<=CAST(COALESCE(NULLIF(pm.meta_value,''),NULLIF(pp.meta_value,''),%d) AS DECIMAL(20,4))",$th)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.SlowDBQuery -- tabele WooCommerce z $wpdb; wartości przez prepare
            $cols=$wpdb->get_col("SHOW COLUMNS FROM {$wpdb->wc_product_meta_lookup}"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- czy WooCommerce 9.2+ ma kolumnę EAN
            if(in_array('global_unique_id',(array)$cols,true))$noean=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} l JOIN {$wpdb->posts} p ON p.ID=l.product_id WHERE p.post_type IN ('product','product_variation') AND p.post_status='publish' AND l.virtual=0 AND (l.global_unique_id IS NULL OR l.global_unique_id='') AND NOT EXISTS (SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent=p.ID AND c.post_type='product_variation')"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela WooCommerce z $wpdb, bez danych z wejścia
        }
        $c=['braki'=>['produkty'=>count($short),'zamowienia'=>$blocked],'niski_stan'=>$low,'bez_ean'=>$noean];
        set_transient('mgoms_dk_panel_m',$c,5*MINUTE_IN_SECONDS);
        return $c;
    }
    /** Sekcje modułów do panelu (opcjonalny klucz `desktop` → `panel`, jak `mobile` → `karta`: najwyżej 10 sekcji po 20 wierszy, z ochroną). */
    private static function module_panels($s){
        $out=[];
        $start=microtime(true);
        foreach(MGOMS_Orders_Api_Mobile::modules() as $id=>$m){
            if(microtime(true)-$start>5)break; // wolny moduł nie zawiesi aplikacji
            $cb=is_array($m['desktop']??null)?($m['desktop']['panel']??null):null;
            if(!is_callable($cb)||!MGOMS_Orders_Api_Mobile::visible($s,$id)||(!empty($m['capability'])&&is_string($m['capability'])&&!current_user_can($m['capability'])))continue;
            try{$raw=call_user_func($cb);}catch(Throwable $e){continue;}
            $raw=self::for_profile($raw);
            $sec=MGOMS_Orders_Api_Mobile::sections($raw,$s);
            if($sec)$out[]=['modul'=>(string)$id,'nazwa'=>self::txt($m['name']??$id,60),'sekcje'=>$sec];
        }
        return $out;
    }
    /**
     * 1.4.1: odbiorca sekcji panelu. Sekcja z polem 'dla' => ['ecommerce', 'kierownik', …] trafia tylko do tych profili (Panel e-commerce,
     * Panel kierownika); sekcja bez pola do każdego profilu z prawem do panelu (jak przed 1.4.1). Nieznane identyfikatory są pomijane.
     */
    private static function for_profile($raw){
        $list=is_array($raw)&&isset($raw['sekcje'])?$raw['sekcje']:$raw;
        if(!is_array($list))return [];
        $p=(string)(self::$sess['acc']['profil']??'');
        $b=self::profile_base($p); // własny profil dostaje sekcje swojego gotowego profilu
        return array_values(array_filter($list,static fn($sec)=>is_array($sec)&&(!isset($sec['dla'])||(is_array($sec['dla'])&&array_intersect([$p,$b],array_map('strval',$sec['dla']))))));
    }
    /** Liczby pakowania z MG Zamówień (`dzien`) za dni [od..do], na osobę; pamięć 10 minut (dzień bieżący) i doba (dni miniony). */
    /** 1.6.3: kasuje zapamiętany dzisiejszy dzień pakowania konta i zespołu (team_days), żeby po spakowaniu liczby nie czekały 10 minut. */
    public static function day_cache_clear($uid=0){
        delete_transient('mgoms_dk_t_all_d');
        $uid=(int)$uid?:get_current_user_id();
        if($uid>0)delete_transient('mgoms_dk_t_u'.$uid.'_d');
    }
    private static function team_days($days,$own){
        $cb=self::packing_cb('dzien');
        if(!$cb)return null;
        $uid=self::$sess['u'];
        $key='mgoms_dk_t_'.($own?'u'.$uid:'all');
        $c=get_transient($key);
        $c=is_array($c)?$c:[];
        $today=wp_date('Y-m-d');
        $t=get_transient($key.'_d');
        $before=$c;
        $out=[];
        foreach($days as $day){
            if($day!==$today&&isset($c[$day])){$out[$day]=$c[$day];continue;}
            if($day===$today&&is_array($t)&&($t['d']??'')===$today){$out[$day]=(array)$t['v'];continue;}
            $r=self::as_account(static fn()=>call_user_func($cb,$day),$own);
            if(is_wp_error($r)||!is_array($r))return null;
            $people=[];
            foreach((array)($r['people']??[]) as $p)if(is_array($p))$people[self::txt($p['name']??'',60)]=[(int)($p['orders']??0),(int)($p['seconds']??0),isset($p['errors'])?(int)$p['errors']:null];
            $out[$day]=$people;
            if($day!==$today)$c[$day]=$people;
            else set_transient($key.'_d',['d'=>$today,'v'=>$people],10*MINUTE_IN_SECONDS);
        }
        if($c!==$before)set_transient($key,array_slice($c,-70,null,true),DAY_IN_SECONDS);
        return $out;
    }
    private static function days_since($ts){
        $tz=wp_timezone();
        $d=(new DateTime('@'.$ts))->setTimezone($tz);
        $end=new DateTime('today',$tz);
        $out=[];
        for($i=0;$d<=$end&&$i<62;$i++){$out[]=$d->format('Y-m-d');$d->modify('+1 day');}
        return $out;
    }
    private static function panel($req,$d){
        unset($req);
        if(!self::has('zamowienia'))return self::err('poza_zakresem',403);
        if(!MGOMS_Orders_Api_Mobile::wc())return self::err('nie_ma',404);
        $s=MGOMS_Orders_Api_Mobile::scope($d);
        $s=self::narrow(MGOMS_Orders_Api_Mobile::effective($s,(int)$d['user']),'panel');
        $mag=null;
        if(self::has('produkty')){
            // Funkcje modułów jak w zwykłych trasach: jako osoba, która dodała komputer, w zakresie modułów komputera.
            $prev=get_current_user_id();
            wp_set_current_user((int)$d['user']);
            try{$mag=self::stock_block()+['moduly'=>self::module_panels($s)];}finally{wp_set_current_user($prev);}
        }
        $out=['zamowienia'=>self::orders_block(),'magazyn'=>$mag,'zespol'=>null];
        if(self::has('zespol')){
            $tz=wp_timezone();
            $month=(new DateTime('first day of this month 00:00',$tz))->getTimestamp();
            $week=(new DateTime('monday this week',$tz))->getTimestamp();
            $days=self::team_days(self::days_since(min($month,$week)),false);
            if($days!==null){
                $today=wp_date('Y-m-d');
                $wk=self::days_since($week);
                $mo=self::days_since($month);
                $people=[];$secs=0;$cnt=0;
                $errs=null;
                foreach($days as $day=>$list)foreach($list as $name=>$row){
                    [$n,$sec]=$row;
                    if(isset($row[2])&&in_array($day,$mo,true))$errs=(int)$errs+(int)$row[2];
                    $people[$name]=$people[$name]??['nazwa'=>$name,'dzis'=>0,'tydzien'=>0,'miesiac'=>0];
                    if($day===$today)$people[$name]['dzis']+=$n;
                    if(in_array($day,$wk,true))$people[$name]['tydzien']+=$n;
                    if(in_array($day,$mo,true)){$people[$name]['miesiac']+=$n;$secs+=$sec;$cnt+=$n;}
                }
                $now=[];
                $kcb=self::packing_cb('kolejka');
                $q=$kcb?self::as_account(static fn()=>call_user_func($kcb,[])):null;
                foreach(is_array($q)?$q:[] as $r)if(is_array($r)&&is_array($r['lock']??null))$now[]=['nazwa'=>self::txt($r['lock']['name']??'',60),'numer'=>self::txt($r['number']??'',40),'od'=>!empty($r['lock']['since'])?gmdate('c',(int)$r['lock']['since']):null,'stanowisko'=>self::txt($r['lock']['station']??'',60)];
                usort($people,static fn($a,$b)=>$b['miesiac']<=>$a['miesiac']);
                $out['zespol']=['osoby'=>array_values($people),'teraz'=>$now,'sredni_czas_sekundy'=>$cnt?(int)round($secs/$cnt):null,'pomylki'=>$errs];
            }
        }
        return $out;
    }
    private static function my_work($req,$d){
        unset($req,$d);
        if(!self::has('zamowienia'))return self::err('poza_zakresem',403);
        if(!MGOMS_Orders_Api_Mobile::wc())return self::err('nie_ma',404);
        $z=self::orders_block();
        $out=['do_spakowania'=>$z['do_spakowania'],'zalegle'=>$z['zalegle'],'moje'=>null];
        if(self::has('pakowanie')){
            $tz=wp_timezone();
            $days=self::team_days(self::days_since((new DateTime('-59 days 00:00',$tz))->getTimestamp()),true);
            if($days!==null){
                // Bez prawa „zespół” MG Zamówienia liczą tylko pakowanie tego konta, więc dzień to suma wszystkich wpisów.
                $per=[];
                foreach($days as $day=>$list){$per[$day]=0;foreach($list as [$n])$per[$day]+=$n;}
                $today=wp_date('Y-m-d');
                $yest=(new DateTime('yesterday',$tz))->format('Y-m-d');
                $week=self::days_since((new DateTime('monday this week',$tz))->getTimestamp());
                $month=self::days_since((new DateTime('first day of this month 00:00',$tz))->getTimestamp());
                $sum=static fn($list)=>array_sum(array_intersect_key($per,array_flip($list)));
                $out['moje']=['dzis'=>$per[$today]??0,'wczoraj'=>$per[$yest]??0,'tydzien'=>$sum($week),'miesiac'=>$sum($month),'najlepszy_dzien'=>$per?max($per):0];
                if($t=self::pack_total(self::$sess['u']))$out['moje']+=$t; // 1.6.2: suma paczek od początku
            }
        }
        return $out;
    }

    /* ----- Zadania modułów (1.5.0, zgłoszenie #46): jedna droga odczytu i zapisu z aplikacji ----- */

    /** Kontekst bieżącego wywołania zadania z aplikacji dla modułu (dziennik: kto, komputer) albo null. Moduł sprawdza method_exists. */
    public static function context(){ return self::$ctx; }
    /**
     * Czy zadanie jest dla tego konta na tym komputerze: pole `prawo` zadania (prawo profilu) jest wymagane; zapis tylko pod prawem zapisu
     * i z uprawnieniem komputera „zapis”; dane osobowe tylko z prawem `dane_kupujacych`; wynik z kwotami tylko z prawem `kwoty`
     * (zadanie bez kwot oznacza moduł: 'kwota' => false); moduł w zakresie modułów komputera; uprawnienie WordPressa: prawdziwe konta mają
     * swoje, konto „MG Pracownik” dostaje na czas wywołania tylko uprawnienie z listy TASK_CAPS.
     */
    private static function task_ok($t,$d){
        $prawo=(string)($t['prawo']??'');
        if(!isset(self::RIGHTS[$prawo])||in_array($prawo,['pakowanie','przejmowanie'],true)||!self::has($prawo))return false;
        if($t['rodzaj']==='zapis'&&!in_array($prawo,self::WRITE,true))return false;
        if(!empty($t['dane_osobowe'])&&!self::has('dane_kupujacych'))return false;
        // 1.6.9 (R2 MG Allegro): 'kwota' => 'sam' = moduł sam pomija kwoty, gdy w context()['prawa'] nie ma `kwoty` (od 1.6.9 kontekst je podaje).
        $kw=$t['kwota']??null;
        if($kw!==false&&$kw!=='sam'&&!self::has('kwoty'))return false;
        $scope=MGOMS_Orders_Api_Mobile::scope($d);
        if(!MGOMS_Orders_Api_Mobile::visible($scope,(string)$t['modul']))return false;
        if((int)($t['poziom']??1)>2)return false; // ustawienia wtyczek i cały WordPress (poziom 3–4) tylko w panelu
        // Komputer nie może więcej niż osoba, która go dodała (jak odczyt w MG OMS Mobile).
        if(!user_can((int)$d['user'],(string)$t['uprawnienie']))return false;
        $u=self::$sess['user'];
        if(self::is_worker($u))return in_array((string)$t['uprawnienie'],self::TASK_CAPS,true);
        return user_can($u,(string)$t['uprawnienie']);
    }
    private static function visible_tasks($d){
        if(!method_exists('MGOMS_Center','tasks')||!method_exists('MGOMS_Center','run_task'))return [];
        $out=[];
        foreach(MGOMS_Center::tasks() as $id=>$t)if(is_array($t)&&self::task_ok($t,$d))$out[$id]=$t;
        return $out;
    }
    private static function task_out($t){
        $params=[];
        foreach((array)$t['parametry'] as $name=>$p){
            $x=['nazwa'=>(string)$name,'typ'=>(string)$p['typ'],'wymagane'=>!empty($p['wymagane']),'opis'=>self::txt($p['opis']??'',300)];
            foreach(['min','max','max_dlugosc'] as $k)if(isset($p[$k])&&is_numeric($p[$k]))$x[$k]=$p[$k]+0;
            if(array_key_exists('domyslna',$p)&&(is_scalar($p['domyslna'])||$p['domyslna']===null))$x['domyslna']=is_string($p['domyslna'])?self::txt($p['domyslna'],200):$p['domyslna'];
            if(isset($p['dozwolone'])&&is_array($p['dozwolone']))$x['dozwolone']=array_values(array_map(static fn($v)=>is_string($v)?self::txt($v,100):$v,array_filter(array_slice($p['dozwolone'],0,200),'is_scalar')));
            $params[]=$x;
        }
        return ['id'=>(string)$t['id'],'modul'=>(string)$t['modul'],'nazwa'=>self::txt($t['nazwa'],120),'opis'=>self::txt($t['opis'],600),'rodzaj'=>(string)$t['rodzaj'],
            'prawo'=>(string)$t['prawo'],'parametry'=>$params,'cofniecie'=>$t['rodzaj']==='zapis'&&!empty($t['cofnij'])&&is_callable($t['cofnij']),
            'bez_cofniecia'=>!empty($t['bez_cofniecia'])?self::txt(is_string($t['bez_cofniecia'])?$t['bez_cofniecia']:'',300):null,
            'w_tle'=>!empty($t['stan'])&&is_callable($t['stan']),'dane_osobowe'=>!empty($t['dane_osobowe']),
            'koszt'=>array_values(array_map(static fn($k)=>self::txt($k,40),array_filter((array)($t['koszt']??[]),'is_scalar')))];
    }
    private static function tasks_list($req,$d){
        unset($req);
        return ['zadania'=>array_values(array_map([__CLASS__,'task_out'],self::visible_tasks($d)))];
    }
    /** Wynik modułu dla aplikacji: same dane (napisy bez HTML, liczby, tak/nie), najwyżej 6 poziomów, 500 pozycji na poziom, 512 KB. */
    /** Budżet elementów jednego czyszczenia (wynik modułu): po jego wyczerpaniu reszta jest pomijana. */
    private static $budget=0;
    private static function clean($v,$depth=0){
        if(--self::$budget<0)return null;
        if(is_string($v)){
            $t=self::txt($v,2000);
            // Bez prawa do danych kupujących adresy e-mail są zakryte (moduł mógł nie oznaczyć zadania jako `dane_osobowe`).
            if(!self::has('dane_kupujacych')){$m=preg_replace('/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/iu','…',$t);$t=is_string($m)?$m:'';}
            return $t;
        }
        if(is_float($v))return is_finite($v)?$v:null;
        if(is_int($v)||is_bool($v)||$v===null)return $v;
        if(!is_array($v)||$depth>6)return null;
        $out=[];
        foreach(array_slice($v,0,500,true) as $k=>$x){
            if(is_object($x)||self::$budget<=0)continue;
            $out[is_int($k)?$k:self::txt($k,60)]=self::clean($x,$depth+1);
        }
        return $out;
    }
    private static function clean_top($v){
        self::$budget=20000;
        $c=self::clean($v);
        $j=wp_json_encode($c);
        return $j===false||strlen($j)>524288?['za_duzo'=>true]:$c;
    }
    /** Krótka blokada (add_option jest niepodzielne): ten sam klucz naraz tylko raz; stara blokada (po 60 s) jest zdejmowana. */
    private static function lock($key){
        $name='mgoms_dk_lock_'.md5($key);
        if(add_option($name,(string)time(),'','no'))return $name;
        if((int)get_option($name,0)<time()-60){delete_option($name);if(add_option($name,(string)time(),'','no'))return $name;}
        return '';
    }
    private static function unlock($name){ if($name!=='')delete_option($name); }
    /**
     * Kontekst wywołania z aplikacji dla modułu (MGOMS_Orders_Api_Desktop::context()): konto, nazwa, komputer, zadanie; od 1.6.9 (R1 MG Allegro)
     * także profil, jego nazwa i `prawa` tego wywołania (prawa profilu ∩ zakres komputera), np. żeby moduł sam pominął kwoty bez prawa `kwoty`.
     */
    private static function ctx_of($d,$zadanie){
        $s=self::$sess;
        return ['aplikacja'=>'MG OMS Desktop','konto'=>$s['u'],'nazwa'=>self::txt($s['user']->display_name,60),'komputer'=>self::txt($d['nazwa'],60),'zadanie'=>$zadanie,
            'profil'=>(string)$s['acc']['profil'],'profil_nazwa'=>self::profile_name($s['acc']['profil']),'prawa'=>array_values((array)$s['prawa'])];
    }
    /** Uprawnienie zadania na czas wywołania: konto „MG Pracownik” dostaje tylko `uprawnienie` zadania; kontekst dla dziennika modułu. */
    private static function as_task($t,$d,$fn){
        $s=self::$sess;
        self::$as=['u'=>$s['u'],'grant'=>self::is_worker($s['user'])?[(string)$t['uprawnienie']]:[],'deny'=>[]];
        self::$ctx=self::ctx_of($d,(string)$t['id']);
        $prev=get_current_user_id();
        add_filter('user_has_cap',[__CLASS__,'caps'],999,4);
        wp_set_current_user($s['u']);
        try{
            return $fn();
        }finally{
            wp_set_current_user($prev);
            remove_filter('user_has_cap',[__CLASS__,'caps'],999);
            self::$as=null;
            self::$ctx=null;
        }
    }
    /** Ten sam Idempotency-Key: zapamiętana odpowiedź (ta sama trasa i treść) albo 409; brak albo zły klucz: 400. Null = pierwsze żądanie. */
    private static function replay($req){
        $ik=(string)$req->get_header('idempotency_key');
        if(!preg_match('/^[A-Za-z0-9_-]{8,64}\z/',$ik))return self::err('zle_parametry',400);
        $prev=get_transient(self::idem_key($ik));
        if(is_array($prev))return ($prev[2]??'')===self::fingerprint($req)?new WP_REST_Response($prev[1],(int)$prev[0]):self::err('klucz_uzyty',409);
        return null;
    }
    private static function task_error_out($e){
        $map=['brak_uprawnien'=>403,'zle_parametry'=>400,'nie_znaleziono'=>404,'konflikt'=>409,'limit'=>429,'niedostepne'=>409,'blad'=>500];
        $code=(string)$e->get_error_code();
        $data=$e->get_error_data();
        $extra=['blad'=>isset($map[$code])?$code:'blad','tekst'=>self::txt($e->get_error_message(),500)];
        if(is_array($data)&&is_array($data['bledy']??null))$extra['bledy']=array_values(array_map(static fn($x)=>self::txt(is_scalar($x)?$x:'',300),array_slice($data['bledy'],0,50)));
        return self::err('zadanie',$map[$code]??500,$extra);
    }
    /** Decyzje z podglądu (wiersze): oczyszczone, najwyżej 1000; te same muszą przyjść w podglądzie i w wykonaniu. */
    private static function rows($b){
        if(!is_array($b['wiersze']??null))return [];
        self::$budget=20000;
        $r=self::clean(array_slice($b['wiersze'],0,1000,true));
        return is_array($r)?$r:[];
    }
    private static function op_key($op){ return 'mgoms_dk_o_'.preg_replace('/[^a-f0-9]/','',(string)$op); }
    /**
     * POST /zadania/{id} {krok, parametry, token, operacja, wiersze}. Kroki: odczyt; podglad (zwraca jednorazowy token na 15 minut dla tej sesji,
     * zadania i parametrów); wykonaj (tylko z tokenem; dane do cofnięcia zostają w sklepie, aplikacja dostaje numer operacji); stan i cofnij
     * (numer operacji tego konta). Zapis i cofnięcie: prawo zapisu i uprawnienie komputera „zapis”. Każde żądanie z Idempotency-Key.
     */
    private static function task_run($req,$d){
        $id=(string)MGOMS_Orders_Api_Mobile::url_id($req);
        $all=method_exists('MGOMS_Center','task')?MGOMS_Center::task($id):null;
        if(!is_array($all))return self::err('nie_ma',404);
        $tasks=self::visible_tasks($d);
        if(!isset($tasks[$id]))return self::err('poza_zakresem',403);
        $t=$tasks[$id];
        $b=self::body($req);
        $krok=is_string($b['krok']??null)?$b['krok']:'';
        $ok=$t['rodzaj']==='odczyt'?['odczyt']:['podglad','wykonaj','stan','cofnij'];
        if(!in_array($krok,$ok,true)||($krok==='stan'&&!(isset($t['stan'])&&is_callable($t['stan']))))return self::err('zle_parametry',400);
        $ik=(string)$req->get_header('idempotency_key');
        $lk=self::lock(self::$sess['sid'].'|'.$ik);
        if($lk==='')return self::err('limit',429,['za'=>2]); // to samo żądanie jeszcze trwa
        try{
            if(($r=self::replay($req)))return $r;
            return self::task_step($req,$d,$t,$id,$b,$krok);
        }finally{
            self::unlock($lk);
        }
    }
    /** Klucz podglądu: jeden ważny podgląd na sesję i zadanie (nowy zastępuje stary), więc tokeny nie zapełniają bazy. */
    private static function preview_key($id){ return 'mgoms_dk_p_'.md5(self::$sess['sid'].'|'.$id); }
    /** Skrót tego, co zatwierdza podgląd: oczyszczone parametry i decyzje z podglądu (wiersze). Null, gdy nie da się go policzyć. */
    private static function preview_hash($clean,$rows){
        $j=wp_json_encode([$clean,$rows]);
        return $j===false?null:hash('sha256',$j);
    }
    private static function task_step($req,$d,$t,$id,$b,$krok){
        $params=is_array($b['parametry']??null)?$b['parametry']:[];
        $run=static fn($k,$p,$extra)=>self::as_task($t,$d,static fn()=>MGOMS_Center::run_task($id,$k,$p,$extra));
        if($krok==='odczyt'){
            $w=$run('odczyt',$params,[]);
            return self::remember($req,is_wp_error($w)?self::task_error_out($w):['wynik'=>self::clean_top($w)]);
        }
        if($krok==='podglad'){
            $clean=MGOMS_Center::task_params($t,$params);
            if(is_wp_error($clean))return self::remember($req,self::task_error_out($clean));
            $rows=self::rows($b);
            $h=self::preview_hash($clean,$rows);
            if($h===null)return self::remember($req,self::err('zle_parametry',400));
            $w=$run('podglad',$params,[]);
            if(is_wp_error($w))return self::remember($req,self::task_error_out($w));
            $token=bin2hex(random_bytes(16));
            set_transient(self::preview_key($id),['k'=>hash('sha256',$token),'h'=>$h],15*MINUTE_IN_SECONDS);
            $out=['podglad'=>self::clean_top($w),'token'=>$token,'koszt'=>self::task_out($t)['koszt'],'bez_cofniecia'=>self::task_out($t)['bez_cofniecia']];
            if(is_array($w)&&isset($w['koszt'])&&(is_numeric($w['koszt'])||is_array($w['koszt'])))$out['koszt_podgladu']=self::clean($w['koszt']);
            return self::remember($req,$out);
        }
        if($krok==='wykonaj'){
            $token=is_string($b['token']??null)?preg_replace('/[^a-f0-9]/','',$b['token']):'';
            $p=get_transient(self::preview_key($id));
            $clean=MGOMS_Center::task_params($t,$params);
            $rows=self::rows($b);
            $h=is_wp_error($clean)?null:self::preview_hash($clean,$rows);
            $bad=self::err('zadanie',409,['blad'=>'podglad','tekst'=>self::x('Open the preview again: it expired or the values changed.')]);
            // Zapis tylko po podglądzie tych samych parametrów i tych samych decyzji (wiersze) w tej sesji (zasada 11).
            if($token===''||!is_array($p)||$h===null||!hash_equals((string)$p['k'],hash('sha256',$token))||!hash_equals((string)$p['h'],$h))return self::remember($req,$bad);
            // Token jednorazowy: zużycie niepodzielne (usuwa go tylko jedno z równoległych żądań).
            if(!delete_transient(self::preview_key($id)))return self::remember($req,$bad);
            $op=bin2hex(random_bytes(8));
            $w=$run('zapisz',$params,['operacja'=>'d'.$op,'wiersze'=>is_array($rows)?$rows:[]]);
            if(is_wp_error($w)){
                self::work(['rodzaj'=>'zmiana','akcja'=>'zadanie','konto'=>self::$sess['u'],'komputer'=>(string)$d['nazwa'],'modul'=>(string)$t['modul'],'zadanie'=>$id,'prawo'=>(string)$t['prawo'],'operacja'=>$op,'wynik'=>'blad','opis'=>(string)$t['nazwa'].' · '.sanitize_key((string)$w->get_error_code())]);
                return self::remember($req,self::task_error_out($w));
            }
            $undo=is_array($w)&&array_key_exists('cofnij',$w)?$w['cofnij']:null;
            $job=is_array($w)&&array_key_exists('zadanie',$w)?$w['zadanie']:null;
            $rec=['u'=>self::$sess['u'],'t'=>$id,'c'=>$undo,'z'=>$job,'k'=>(string)$d['nazwa'],'at'=>time()];
            // Dane do cofnięcia najwyżej 64 KB i 7 dni (zapis w bazie sklepu); za duże: operacja zostaje (praca w tle), bez cofnięcia, z flagą.
            $lost=false;
            if(strlen((string)maybe_serialize($rec))>65536){$rec['c']=null;$lost=$undo!==null;}
            if(strlen((string)maybe_serialize($rec))>65536)$rec['z']=null;
            $stored=set_transient(self::op_key($op),$rec,7*DAY_IN_SECONDS);
            self::work(['rodzaj'=>'zmiana','akcja'=>'zadanie','konto'=>self::$sess['u'],'komputer'=>(string)$d['nazwa'],'modul'=>(string)$t['modul'],'zadanie'=>$id,'prawo'=>(string)$t['prawo'],'operacja'=>$op,'wynik'=>'ok','opis'=>self::work_text($w,(string)$t['nazwa'])]);
            $res=is_array($w)?array_diff_key($w,['cofnij'=>1]):$w;
            return self::remember($req,['wynik'=>self::clean_top($res),'operacja'=>$op,'cofniecie'=>$stored&&$rec['c']!==null&&!empty($t['cofnij']),'cofniecie_utracone'=>$lost||(!$stored&&$undo!==null),'w_tle'=>$stored&&$rec['z']!==null]);
        }
        // stan i cofnij: operacja tego konta
        $op=is_string($b['operacja']??null)?preg_replace('/[^a-f0-9]/','',$b['operacja']):'';
        $rec=$op!==''?get_transient(self::op_key($op)):false;
        if(!is_array($rec)||(int)$rec['u']!==self::$sess['u']||$rec['t']!==$id)return self::remember($req,self::err('nie_ma',404));
        if($krok==='stan'){
            $w=$run('stan',[],['operacja'=>'d'.$op,'zadanie'=>$rec['z']]);
            if(is_wp_error($w))return self::remember($req,self::task_error_out($w));
            if(is_array($w)){
                if(array_key_exists('zadanie',$w))$rec['z']=$w['zadanie'];
                if(array_key_exists('cofnij',$w))$rec['c']=$w['cofnij'];
                if(strlen((string)maybe_serialize($rec))>65536)$rec['c']=null;
                set_transient(self::op_key($op),$rec,7*DAY_IN_SECONDS);
            }
            $res=is_array($w)?array_diff_key($w,['cofnij'=>1]):$w;
            return self::remember($req,['stan'=>self::clean_top($res),'gotowe'=>is_array($w)&&isset($w['gotowe'])?(bool)$w['gotowe']:null]);
        }
        if(empty($t['cofnij'])||!is_callable($t['cofnij'])||$rec['c']===null)return self::remember($req,self::err('zadanie',409,['blad'=>'niedostepne','tekst'=>self::txt(is_string($t['bez_cofniecia']??null)?$t['bez_cofniecia']:self::x('This change cannot be undone.'),300)]));
        // Cofnięcie niepodzielne: rekord znika przed wywołaniem (drugie równoległe cofnięcie dostaje 404), przy błędzie wraca.
        if(!delete_transient(self::op_key($op)))return self::remember($req,self::err('nie_ma',404));
        $w=$run('cofnij',[],['operacja'=>'d'.$op,'cofnij'=>$rec['c']]);
        if(is_wp_error($w)){set_transient(self::op_key($op),$rec,7*DAY_IN_SECONDS);return self::remember($req,self::task_error_out($w));}
        self::work_undone($op,self::$sess['u']);
        self::work(['rodzaj'=>'zmiana','akcja'=>'cofniecie','konto'=>self::$sess['u'],'komputer'=>(string)$d['nazwa'],'modul'=>(string)$t['modul'],'zadanie'=>$id,'prawo'=>(string)$t['prawo'],'operacja'=>$op,'wynik'=>'ok','opis'=>(string)$t['nazwa']]);
        return self::remember($req,['wynik'=>self::clean_top($w),'cofnieto'=>true]);
    }

    /* ----- Dziennik pracy (1.5.1, prośba właściciela 28.11.2026: „Cały dziennik log gdzieś też osobno”) ----- */

    const KEEP=[30,90,180,365];
    const DB_VER='4';
    private static function table(){ global $wpdb; return $wpdb->prefix.'mgoms_desktop_dziennik'; }
    /** Tabela dziennika pracy (własna, z indeksami): tworzona przy pierwszym wpisie; sprzątanie w tle raz na dobę. */
    private static function ensure_table(){
        if(get_option('mgoms_center_desktop_db','')===self::DB_VER)return true;
        global $wpdb;
        $t=self::table();
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$t} (\n id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n t int(10) unsigned NOT NULL,\n konto bigint(20) unsigned NOT NULL DEFAULT 0,\n nazwa varchar(60) NOT NULL DEFAULT '',\n profil varchar(40) NOT NULL DEFAULT '',\n komputer varchar(60) NOT NULL DEFAULT '',\n urzadzenie varchar(12) NOT NULL DEFAULT '',\n rodzaj varchar(10) NOT NULL DEFAULT '',\n akcja varchar(20) NOT NULL DEFAULT '',\n modul varchar(40) NOT NULL DEFAULT '',\n zadanie varchar(100) NOT NULL DEFAULT '',\n prawo varchar(20) NOT NULL DEFAULT '',\n szczegol varchar(30) NOT NULL DEFAULT '',\n operacja varchar(16) NOT NULL DEFAULT '',\n wynik varchar(10) NOT NULL DEFAULT '',\n opis varchar(300) NOT NULL DEFAULT '',\n cofnal bigint(20) unsigned NOT NULL DEFAULT 0,\n cofniete int(10) unsigned NOT NULL DEFAULT 0,\n PRIMARY KEY  (id),\n KEY t (t),\n KEY konto (konto,t),\n KEY modul (modul,t),\n KEY operacja (operacja)\n) ".$wpdb->get_charset_collate().";");
        // 1.5.1: aktywność pracowników (zapis tylko po włączeniu w pulpicie): jeden wiersz na konto, komputer i dzień, sekundy aktywne i bez ruchu.
        // 1.5.2: aktywność według identyfikatora komputera (zmiana nazwy nie dzieli statystyk); nazwa to ostatnia znana nazwa komputera.
        dbDelta("CREATE TABLE {$wpdb->prefix}mgoms_desktop_aktywnosc2 (\n konto bigint(20) unsigned NOT NULL,\n urzadzenie varchar(12) NOT NULL DEFAULT '',\n komputer varchar(60) NOT NULL DEFAULT '',\n dzien char(10) NOT NULL,\n aktywne int(10) unsigned NOT NULL DEFAULT 0,\n bez_ruchu int(10) unsigned NOT NULL DEFAULT 0,\n od int(10) unsigned NOT NULL DEFAULT 0,\n ost int(10) unsigned NOT NULL DEFAULT 0,\n PRIMARY KEY  (konto,urzadzenie,dzien),\n KEY dzien (dzien)\n) ".$wpdb->get_charset_collate().";");
        self::migrate_activity();
        $ok=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($t)))===$t&&$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.'mgoms_desktop_aktywnosc2')))===$wpdb->prefix.'mgoms_desktop_aktywnosc2'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- sprawdzenie, czy własne tabele powstały
        if($ok===false)return false;
        update_option('mgoms_center_desktop_db',self::DB_VER,false);
        if(!wp_next_scheduled('mgoms_center_desktop_sprzatanie'))wp_schedule_event(time()+HOUR_IN_SECONDS,'daily','mgoms_center_desktop_sprzatanie');
        return true;
    }
    /** Wpis w dzienniku pracy: imię i profil pracownika z chwili wpisu, komputer, rodzaj (zmiana albo logowanie), moduł, zadanie, wynik, opis bez HTML i e-maili. */
    private static function work($row){
        try{
            if(!self::ensure_table())return;
            global $wpdb;
            $u=!empty($row['konto'])?get_userdata((int)$row['konto']):null;
            $a=$u?self::acc($u):null;
            $opis=preg_replace('/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/iu','…',self::txt($row['opis']??'',300));
            $wpdb->insert($wpdb->prefix.'mgoms_desktop_dziennik',['t'=>isset($row['t'])&&(int)$row['t']>0?min(time(),(int)$row['t']):time(),'konto'=>(int)($row['konto']??0),'nazwa'=>self::txt($u?$u->display_name:'',60),'profil'=>$a?self::txt(self::profile_name($a['profil']),40):'',
                'komputer'=>self::txt($row['komputer']??'',60),'urzadzenie'=>preg_replace('/[^a-z0-9]/','',(string)($row['urzadzenie']??self::$dev_id)),'rodzaj'=>(string)$row['rodzaj'],'akcja'=>self::txt($row['akcja']??'',20),'modul'=>self::txt($row['modul']??'',40),'zadanie'=>self::txt($row['zadanie']??'',100),'prawo'=>sanitize_key((string)($row['prawo']??'')),'szczegol'=>sanitize_key((string)($row['szczegol']??'')),
                'operacja'=>preg_replace('/[^a-f0-9]/','',(string)($row['operacja']??'')),'wynik'=>self::txt($row['wynik']??'ok',10),'opis'=>is_string($opis)?$opis:''],
                ['%d','%d','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s'])===false&&delete_option('mgoms_center_desktop_db'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy; nieudany zapis (np. tabela zniknęła po przenosinach): następny wpis utworzy ją od nowa
        }catch(Throwable $e){} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- dziennik nie może zatrzymać pracy
    }
    private static function work_undone($op,$who){
        global $wpdb;
        if(get_option('mgoms_center_desktop_db','')!==self::DB_VER)return;
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}mgoms_desktop_dziennik SET wynik=%s, cofnal=%d, cofniete=%d WHERE operacja=%s AND akcja=%s",'cofniete',(int)$who,time(),preg_replace('/[^a-f0-9]/','',(string)$op),'zadanie')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy
    }
    /** Krótki opis wyniku modułu do dziennika: jego `opis` albo `komunikat`, inaczej nazwa zadania i liczba zmian. */
    private static function work_text($w,$name){
        if(is_array($w)){
            if(isset($w['zmieniono'])&&is_numeric($w['zmieniono']))return sprintf(self::x('%1$s: changed %2$d'),$name,(int)$w['zmieniono']);
        }
        return $name;
    }
    /** Ostatnie 300 wpisów dziennika pracy w kształcie dziennika karty pulpitu. */
    private static function work_recent(){
        global $wpdb;
        if(get_option('mgoms_center_desktop_db','')!==self::DB_VER)return [];
        $rows=$wpdb->get_results($wpdb->prepare("SELECT t, konto, akcja, komputer, zadanie, opis FROM {$wpdb->prefix}mgoms_desktop_dziennik ORDER BY id DESC LIMIT %d",300),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy
        $map=['zadanie'=>'task','cofniecie'=>'task_undo'];
        return array_map(static fn($r)=>['t'=>(int)$r['t'],'u'=>0,'k'=>(int)$r['konto'],'a'=>$map[$r['akcja']]??$r['akcja'],'i'=>trim(($r['zadanie']!==''?$r['zadanie'].' · ':'').($r['opis']!==''&&$r['zadanie']===''?$r['opis'].' · ':'').$r['komputer'],' ·')],is_array($rows)?$rows:[]);
    }
    /** Sprzątanie w tle: wpisy starsze niż okres przechowywania, partiami po 1000 (kolejna partia za minutę). */
    public static function cleanup(){
        global $wpdb;
        if(get_option('mgoms_center_desktop_db','')!==self::DB_VER)return 0;
        $cut=time()-self::settings()['dziennik_dni']*DAY_IN_SECONDS;
        $n=(int)$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE t < %d ORDER BY id LIMIT 1000",$cut)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy, partia
        $n=max($n,(int)$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE dzien < %s LIMIT 1000",wp_date('Y-m-d',$cut)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela aktywności, partia
        if($n>=1000&&!wp_next_scheduled('mgoms_center_desktop_sprzatanie_dalej'))wp_schedule_single_event(time()+MINUTE_IN_SECONDS,'mgoms_center_desktop_sprzatanie_dalej');
        return $n;
    }
    /**
     * GET /dziennik-pracy?konto=&modul=&rodzaj=zmiany|logowania&od=RRRR-MM-DD&do=&szukaj=&strona=: wpisy od najnowszych (50 na stronę),
     * podsumowanie i listy do filtrów. Bez prawa „Dziennik pracy zespołu” tylko własne wpisy konta.
     */
    private static function worklog($req,$d){
        unset($d);
        if(!is_array(self::$sess))return self::no_session(); // 1.6.10: dziennik tylko z sesją pracownika
        global $wpdb;
        $team=self::has('dziennik_zespolu');
        $p=[];
        foreach(['konto','modul','rodzaj','od','do','szukaj','strona'] as $k){$v=MGOMS_Orders_Api_Mobile::param($req,$k);if($v===false)return self::err('zle_parametry',400);$p[$k]=$v===null?'':trim($v);}
        foreach(['od','do'] as $k)if($p[$k]!==''&&(!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/',$p[$k],$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])))return self::err('zle_parametry',400);
        if($p['rodzaj']!==''&&!in_array($p['rodzaj'],['zmiany','logowania'],true))return self::err('zle_parametry',400);
        if($p['modul']!==''&&!preg_match('/^[a-z0-9_-]{1,40}\z/',$p['modul']))return self::err('zle_parametry',400);
        if(strlen($p['szukaj'])>100||($p['konto']!==''&&!ctype_digit($p['konto'])))return self::err('zle_parametry',400);
        $page=max(1,min(1000,(int)$p['strona']));
        $empty=['wpisy'=>[],'strona'=>1,'stron'=>0,'razem'=>0,'podsumowanie'=>['zmiany'=>0,'pracownicy'=>0,'cofniete'=>0,'bledy'=>0],'zespol'=>$team,'konta'=>[],'moduly'=>[],'przechowywanie_dni'=>self::settings()['dziennik_dni'],'wg_kont'=>[]];
        if(get_option('mgoms_center_desktop_db','')!==self::DB_VER)return $empty;
        // Jedno stałe zapytanie z wszystkimi warunkami (puste filtry wyłączone wartością w zapytaniu), wartości tylko przez prepare.
        $konto=$team?($p['konto']!==''?(int)$p['konto']:0):self::$sess['u'];
        $tz=wp_timezone();
        $from=$p['od']!==''?(new DateTime($p['od'].' 00:00:00',$tz))->getTimestamp():0;
        $to=$p['do']!==''?(new DateTime($p['do'].' 00:00:00',$tz))->modify('+1 day')->getTimestamp():4294967295;
        $rodzaj=$p['rodzaj']===''?'':($p['rodzaj']==='zmiany'?'zmiana':'logowanie');
        $like=$p['szukaj']!==''?'%'.$wpdb->esc_like(sanitize_text_field($p['szukaj'])).'%':'';
        $a=[$from,$to,$konto,$konto,$p['modul'],$p['modul'],$rodzaj,$rodzaj,$like,$like,$like,$like,$like];
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy
        $sum=$wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS razem, SUM(rodzaj='zmiana') AS zmiany, COUNT(DISTINCT konto) AS pracownicy, SUM(wynik='cofniete') AS cofniete, SUM(wynik='blad') AS bledy FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE t >= %d AND t < %d AND (%d = 0 OR konto = %d) AND (%s = '' OR modul = %s) AND (%s = '' OR rodzaj = %s) AND (%s = '' OR opis LIKE %s OR zadanie LIKE %s OR nazwa LIKE %s OR komputer LIKE %s)",$a),ARRAY_A);
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE t >= %d AND t < %d AND (%d = 0 OR konto = %d) AND (%s = '' OR modul = %s) AND (%s = '' OR rodzaj = %s) AND (%s = '' OR opis LIKE %s OR zadanie LIKE %s OR nazwa LIKE %s OR komputer LIKE %s) ORDER BY id DESC LIMIT %d OFFSET %d",array_merge($a,[50,($page-1)*50])),ARRAY_A);
        // Statystyki zespołu (właściciel 28.11.2026: „kto ile wystawił”): za okres i filtry, według konta i rodzaju zmiany. Sprzedaż i pakowanie z modułów (desktop → panel).
        $by=$wpdb->get_results($wpdb->prepare("SELECT konto, MAX(nazwa) AS nazwa, SUM(akcja='zadanie') AS zmiany, SUM(prawo='oferty' AND akcja='zadanie' AND wynik<>'blad') AS oferty, SUM(prawo='ceny' AND akcja='zadanie' AND wynik<>'blad') AS ceny, SUM(prawo='produkty_zmiana' AND akcja='zadanie' AND wynik<>'blad') AS produkty, SUM(prawo='zamowienia_zmiana' AND akcja='zadanie' AND wynik<>'blad') AS zamowienia, SUM(prawo='tresci' AND akcja='zadanie' AND wynik<>'blad') AS tresci, SUM(wynik='blad') AS odrzucone, SUM(wynik='cofniete') AS cofniete, SUM(akcja='login') AS logowania FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE t >= %d AND t < %d AND (%d = 0 OR konto = %d) AND (%s = '' OR modul = %s) AND (%s = '' OR rodzaj = %s) AND (%s = '' OR opis LIKE %s OR zadanie LIKE %s OR nazwa LIKE %s OR komputer LIKE %s) AND konto > %d GROUP BY konto ORDER BY zmiany DESC, nazwa LIMIT 200",array_merge($a,[0])),ARRAY_A);
        $people=$team?$wpdb->get_results($wpdb->prepare("SELECT konto, MAX(nazwa) AS nazwa FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE konto > %d GROUP BY konto ORDER BY nazwa LIMIT 200",0),ARRAY_A):[];
        $own=$team?0:self::$sess['u'];
        $mods=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT modul FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE modul <> %s AND (%d = 0 OR konto = %d) LIMIT 50",'',$own,$own));
        // phpcs:enable
        $names=[];
        $out=[];
        foreach(is_array($rows)?$rows:[] as $r){
            $c=(int)$r['cofnal'];
            if($c&&!isset($names[$c])){$cu=get_userdata($c);$names[$c]=$cu?self::txt($cu->display_name,60):'';}
            $op=(string)$r['operacja'];
            $can=$r['akcja']==='zadanie'&&$r['wynik']==='ok'&&(int)$r['konto']===self::$sess['u']&&$op!==''&&is_array(get_transient(self::op_key($op)));
            $out[]=['id'=>(int)$r['id'],'czas'=>gmdate('c',(int)$r['t']),'konto'=>['id'=>(int)$r['konto'],'nazwa'=>(string)$r['nazwa']],'profil'=>(string)$r['profil'],'komputer'=>(string)$r['komputer'],
                'rodzaj'=>$r['rodzaj']==='zmiana'?'zmiana':'logowanie','akcja'=>(string)$r['akcja'],'modul'=>(string)$r['modul'],'zadanie'=>(string)$r['zadanie'],'operacja'=>$op,'wynik'=>(string)$r['wynik'],
                'opis'=>(string)$r['opis'],'cofnal'=>$c?($names[$c]??''):null,'cofniete'=>(int)$r['cofniete']?gmdate('c',(int)$r['cofniete']):null,'mozna_cofnac'=>$can];
        }
        $total=(int)($sum['razem']??0);
        return ['wpisy'=>$out,'strona'=>$page,'stron'=>(int)ceil($total/50),'razem'=>$total,
            'podsumowanie'=>['zmiany'=>(int)($sum['zmiany']??0),'pracownicy'=>(int)($sum['pracownicy']??0),'cofniete'=>(int)($sum['cofniete']??0),'bledy'=>(int)($sum['bledy']??0)],
            'zespol'=>$team,'konta'=>array_map(static fn($x)=>['id'=>(int)$x['konto'],'nazwa'=>(string)$x['nazwa']],is_array($people)?$people:[]),
            'moduly'=>array_values(array_map('strval',(array)$mods)),'przechowywanie_dni'=>self::settings()['dziennik_dni'],
            'wg_kont'=>array_map(static fn($x)=>['konto'=>['id'=>(int)$x['konto'],'nazwa'=>(string)$x['nazwa']],'zmiany'=>(int)$x['zmiany'],'wystawione'=>(int)$x['oferty'],'ceny'=>(int)$x['ceny'],'produkty'=>(int)$x['produkty'],'zamowienia'=>(int)$x['zamowienia'],'tresci'=>(int)$x['tresci'],'odrzucone'=>(int)$x['odrzucone'],'cofniete'=>(int)$x['cofniete'],'logowania'=>(int)$x['logowania']],is_array($by)?$by:[])];
    }
    /* ----- Aktywność pracowników (1.5.1, właściciel 28.11.2026; domyślnie wyłączona, tylko odczyt Administratora) ----- */

    /**
     * POST /konto/aktywnosc {stan: aktywny|bez_ruchu}: znacznik co kilka minut. Bez włączenia w pulpicie nic nie zapisuje ({zapis: false}).
     * Czas od poprzedniego znacznika (najwyżej 10 minut) dolicza się do zgłoszonego stanu; częściej niż co minutę: pominięte.
     */
    private static function activity_ping($req,$d){
        if(!self::settings()['aktywnosc'])return ['zapis'=>false];
        $b=self::body($req);
        $stan=is_string($b['stan']??null)&&in_array($b['stan'],['aktywny','bez_ruchu'],true)?$b['stan']:null;
        if($stan===null)return self::err('zle_parametry',400);
        if(!self::ensure_table())return ['zapis'=>false];
        $key='mgoms_dk_a_'.self::$sess['sid'];
        $last=(int)get_transient($key);
        $now=time();
        if($last&&$now-$last<60)return ['zapis'=>true,'pominieto'=>true];
        set_transient($key,$now,HOUR_IN_SECONDS);
        // Najwyżej 5 minut od poprzedniego znacznika (uśpiony komputer nie dolicza czasu); po północy liczy się od nowa.
        $sec=$last&&wp_date('Y-m-d',$last)===wp_date('Y-m-d',$now)?min(300,$now-$last):0;
        global $wpdb;
        $col=$stan==='aktywny'?'aktywne':'bez_ruchu';
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}mgoms_desktop_aktywnosc2 (konto, urzadzenie, komputer, dzien, aktywne, bez_ruchu, od, ost) VALUES (%d, %s, %s, %s, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE aktywne = aktywne + %d, bez_ruchu = bez_ruchu + %d, ost = %d, komputer = VALUES(komputer)",
            self::$sess['u'],(string)$d['id'],self::txt($d['nazwa'],60),wp_date('Y-m-d'),$col==='aktywne'?$sec:0,$col==='bez_ruchu'?$sec:0,$now,$now,$col==='aktywne'?$sec:0,$col==='bez_ruchu'?$sec:0,$now)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela aktywności
        return ['zapis'=>true];
    }
    private static function activity_rows(){
        global $wpdb;
        if(get_option('mgoms_center_desktop_db','')!==self::DB_VER)return false;
        return (bool)$wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto > %d LIMIT 1",0)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela aktywności
    }
    /**
     * 1.5.2: przeniesienie aktywności z tabeli sprzed 1.5.2 (według nazwy komputera) do tabeli według identyfikatora: nazwa zamieniana na identyfikator
     * istniejącego komputera, inaczej stały zastępczy identyfikator z nazwy; wiersze tego samego dnia sumowane. Wpisom dziennika dopisywany identyfikator.
     */
    private static function migrate_activity(){
        global $wpdb;
        $old=$wpdb->prefix.'mgoms_desktop_aktywnosc';
        if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($old)))!==$old)return; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- czy jest tabela sprzed 1.5.2
        $ids=[];
        foreach(MGOMS_Orders_Api_Mobile::devices() as $id=>$x)if(MGOMS_Orders_Api_Mobile::kind($x)==='komputer'&&!isset($ids[(string)($x['nazwa']??'')]))$ids[(string)($x['nazwa']??'')]=(string)$id;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- jednorazowe przeniesienie własnych tabel łącznika
        foreach((array)$wpdb->get_col("SELECT DISTINCT komputer FROM {$wpdb->prefix}mgoms_desktop_aktywnosc") as $name){
            $id=$ids[$name]??'n'.substr(md5((string)$name),0,11);
            $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}mgoms_desktop_aktywnosc2 (konto, urzadzenie, komputer, dzien, aktywne, bez_ruchu, od, ost) SELECT o.konto, %s, o.komputer, o.dzien, o.aktywne, o.bez_ruchu, o.od, o.ost FROM {$wpdb->prefix}mgoms_desktop_aktywnosc o WHERE o.komputer = %s ON DUPLICATE KEY UPDATE {$wpdb->prefix}mgoms_desktop_aktywnosc2.aktywne = {$wpdb->prefix}mgoms_desktop_aktywnosc2.aktywne + VALUES(aktywne), {$wpdb->prefix}mgoms_desktop_aktywnosc2.bez_ruchu = {$wpdb->prefix}mgoms_desktop_aktywnosc2.bez_ruchu + VALUES(bez_ruchu), {$wpdb->prefix}mgoms_desktop_aktywnosc2.od = LEAST({$wpdb->prefix}mgoms_desktop_aktywnosc2.od, VALUES(od)), {$wpdb->prefix}mgoms_desktop_aktywnosc2.ost = GREATEST({$wpdb->prefix}mgoms_desktop_aktywnosc2.ost, VALUES(ost))",$id,$name));
        }
        foreach($ids as $name=>$id)$wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}mgoms_desktop_dziennik SET urzadzenie = %s WHERE urzadzenie = %s AND komputer = %s",$id,'',$name));
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}mgoms_desktop_aktywnosc"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- stara tabela łącznika, dane przeniesione wyżej
        // phpcs:enable
    }
    private static function activity_delete($uid){
        global $wpdb;
        if(get_option('mgoms_center_desktop_db','')!==self::DB_VER)return 0;
        return (int)$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto = %d",(int)$uid)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela aktywności
    }
    /**
     * GET /aktywnosc?od=&do=&konto=&komputer=: tylko z prawem `aktywnosc_zespolu` (profile oparte na Administratorze). Domyślnie ostatnie 7 dni.
     * podsumowanie: według konta i komputera (dni, minuty aktywne i bez ruchu, pierwszy i ostatni znak), zdarzenia: logowania i wylogowania z powodem.
     */
    private static function activity($req,$d){
        unset($d);
        if(!self::has('aktywnosc_zespolu'))return self::err('poza_zakresem',403);
        global $wpdb;
        $p=[];
        foreach(['od','do','konto','komputer','urzadzenie'] as $k){$v=MGOMS_Orders_Api_Mobile::param($req,$k);if($v===false)return self::err('zle_parametry',400);$p[$k]=$v===null?'':trim($v);}
        foreach(['od','do'] as $k)if($p[$k]!==''&&(!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/',$p[$k],$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])))return self::err('zle_parametry',400);
        if(($p['konto']!==''&&!ctype_digit($p['konto']))||strlen($p['komputer'])>60||($p['urzadzenie']!==''&&!preg_match('/^[a-z0-9]{12}\z/',$p['urzadzenie'])))return self::err('zle_parametry',400);
        $tz=wp_timezone();
        $od=$p['od']!==''?$p['od']:(new DateTime('-6 days',$tz))->format('Y-m-d');
        $do=$p['do']!==''?$p['do']:wp_date('Y-m-d');
        $from=(new DateTime($od.' 00:00:00',$tz))->getTimestamp();
        $to=(new DateTime($do.' 00:00:00',$tz))->modify('+1 day')->getTimestamp();
        $konto=(int)($p['konto']!==''?$p['konto']:0);
        $dev=preg_replace('/[^a-z0-9]/','',$p['urzadzenie']);
        // Filtr „komputer” (nazwa) zamieniany na identyfikator, gdy taki komputer jest; inaczej szuka po zapisanej nazwie.
        $pcs=MGOMS_Orders_Api_Mobile::devices();
        $pc=self::txt($p['komputer'],60);
        if($pc!==''&&$dev===''){foreach($pcs as $id=>$x)if((string)($x['nazwa']??'')===$pc){$dev=(string)$id;$pc='';break;}}
        $out=['zapis_wlaczony'=>self::settings()['aktywnosc'],'od'=>$od,'do'=>$do,'podsumowanie'=>[],'zdarzenia'=>[]];
        if(get_option('mgoms_center_desktop_db','')!==self::DB_VER)return $out;
        $name=static fn($id,$stored)=>isset($pcs[$id]['nazwa'])?self::txt($pcs[$id]['nazwa'],60):(string)$stored;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- własne tabele aktywności i dziennika pracy
        $rows=$wpdb->get_results($wpdb->prepare("SELECT konto, urzadzenie, MAX(komputer) AS komputer, COUNT(*) AS dni, SUM(aktywne) AS aktywne, SUM(bez_ruchu) AS bez_ruchu, MIN(od) AS pierwsze, MAX(ost) AS ostatnie FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE dzien >= %s AND dzien <= %s AND (%d = 0 OR konto = %d) AND (%s = '' OR urzadzenie = %s) AND (%s = '' OR komputer = %s) GROUP BY konto, urzadzenie ORDER BY aktywne DESC LIMIT 500",$od,$do,$konto,$konto,$dev,$dev,$pc,$pc),ARRAY_A);
        $ev=$wpdb->get_results($wpdb->prepare("SELECT t, konto, nazwa, profil, komputer, urzadzenie, akcja, szczegol FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE rodzaj = %s AND t >= %d AND t < %d AND (%d = 0 OR konto = %d) AND (%s = '' OR urzadzenie = %s) AND (%s = '' OR komputer = %s) ORDER BY id DESC LIMIT 500",'logowanie',$from,$to,$konto,$konto,$dev,$dev,$pc,$pc),ARRAY_A);
        $cnt=$wpdb->get_results($wpdb->prepare("SELECT konto, urzadzenie, SUM(akcja='login') AS logowania, SUM(akcja='failed') AS nieudane FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE rodzaj = %s AND t >= %d AND t < %d AND (%d = 0 OR konto = %d) AND (%s = '' OR urzadzenie = %s) AND (%s = '' OR komputer = %s) GROUP BY konto, urzadzenie LIMIT 1000",'logowanie',$from,$to,$konto,$konto,$dev,$dev,$pc,$pc),ARRAY_A);
        // phpcs:enable
        $c=[];
        foreach(is_array($cnt)?$cnt:[] as $x)$c[$x['konto'].'|'.$x['urzadzenie']]=[(int)$x['logowania'],(int)$x['nieudane']];
        foreach(is_array($rows)?$rows:[] as $x){
            $u=get_userdata((int)$x['konto']);
            $k=$x['konto'].'|'.$x['urzadzenie'];
            $out['podsumowanie'][]=['konto'=>['id'=>(int)$x['konto'],'nazwa'=>$u?self::txt($u->display_name,60):''],'urzadzenie'=>(string)$x['urzadzenie'],'komputer'=>$name($x['urzadzenie'],$x['komputer']),'dni'=>(int)$x['dni'],
                'aktywne_min'=>(int)round((int)$x['aktywne']/60),'bez_ruchu_min'=>(int)round((int)$x['bez_ruchu']/60),'pierwsze'=>(int)$x['pierwsze']?gmdate('c',(int)$x['pierwsze']):null,
                'ostatnie'=>(int)$x['ostatnie']?gmdate('c',(int)$x['ostatnie']):null,'logowania'=>$c[$k][0]??0,'nieudane'=>$c[$k][1]??0];
        }
        foreach(is_array($ev)?$ev:[] as $x)$out['zdarzenia'][]=['czas'=>gmdate('c',(int)$x['t']),'konto'=>['id'=>(int)$x['konto'],'nazwa'=>(string)$x['nazwa']],'profil'=>(string)$x['profil'],'urzadzenie'=>(string)$x['urzadzenie'],'komputer'=>$name($x['urzadzenie'],$x['komputer']),'zdarzenie'=>(string)$x['akcja'],'szczegol'=>(string)$x['szczegol']];
        return $out;
    }

    /* ----- RODO (fundament 13): eksport i usuwanie danych pracownika w narzędziach prywatności WordPressa ----- */

    public static function privacy_export($email,$page=1){
        $u=get_user_by('email',(string)$email);
        $items=[];
        $done=true;
        if($u){
            $a=self::acc($u);
            if($a&&(int)$page===1){
                $items[]=['group_id'=>'mgoms-desktop-konto','group_label'=>self::x('MG OMS Desktop: employee account'),'item_id'=>'konto-'.$u->ID,'data'=>[
                    ['name'=>self::x('Profile'),'value'=>self::profile_name($a['profil'])],['name'=>self::x('Last login'),'value'=>self::fmt($a['ost']??0)],
                    ['name'=>self::x('State'),'value'=>self::x(!empty($a['wyl'])?'disabled':'active')],['name'=>self::x('Employee card'),'value'=>self::x(!empty($a['karta'])?'yes':'no')],
                    ['name'=>self::x('Form of address'),'value'=>self::x(['on'=>'he (masculine forms)','ona'=>'she (feminine forms)'][(string)($a['ust']['forma']??'')]??'neutral')]]];
            }
            if($a&&(int)$page===1){
                $ust=get_user_meta($u->ID,self::META_UST,true);
                if(is_array($ust)&&$ust)$items[]=['group_id'=>'mgoms-desktop-konto','group_label'=>self::x('MG OMS Desktop: employee account'),'item_id'=>'ustawienia-'.$u->ID,'data'=>[['name'=>self::x('Settings of the account'),'value'=>(string)wp_json_encode($ust)]]];
                foreach([self::OPT_LOG,self::OPT_LOG_IN,self::OPT_LOG_OPS] as $opt)foreach((array)get_option($opt,[]) as $i=>$e)if(is_array($e)&&((int)($e['k']??0)===$u->ID||(int)($e['u']??0)===$u->ID))
                    $items[]=['group_id'=>'mgoms-desktop-konto','group_label'=>self::x('MG OMS Desktop: employee account'),'item_id'=>$opt.'-'.$i,'data'=>[['name'=>self::x('Time'),'value'=>self::fmt((int)($e['t']??0))],['name'=>self::x('Action'),'value'=>(string)($e['a']??'')],['name'=>self::x('Description'),'value'=>(string)($e['i']??'')]]];
            }
            global $wpdb;
            if(get_option('mgoms_center_desktop_db','')===self::DB_VER){
                $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mgoms_desktop_dziennik WHERE konto = %d ORDER BY id LIMIT %d OFFSET %d",$u->ID,500,(max(1,(int)$page)-1)*500),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy
                foreach(is_array($rows)?$rows:[] as $r)$items[]=['group_id'=>'mgoms-desktop-dziennik','group_label'=>self::x('MG OMS Desktop: work log'),'item_id'=>'wpis-'.$r['id'],'data'=>[
                    ['name'=>self::x('Time'),'value'=>self::fmt((int)$r['t'])],['name'=>self::x('Computer'),'value'=>$r['komputer']],['name'=>self::x('Action'),'value'=>$r['akcja'].($r['zadanie']!==''?' · '.$r['zadanie']:'')],
                    ['name'=>self::x('Result'),'value'=>$r['wynik']],['name'=>self::x('Description'),'value'=>$r['opis']]]];
                $done=!is_array($rows)||count($rows)<500;
                if((int)$page===1){
                    $act=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto = %d ORDER BY dzien LIMIT %d",$u->ID,1000),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela aktywności
                    foreach(is_array($act)?$act:[] as $x)$items[]=['group_id'=>'mgoms-desktop-aktywnosc','group_label'=>self::x('MG OMS Desktop: activity'),'item_id'=>'aktywnosc-'.$x['dzien'].'-'.$x['urzadzenie'],'data'=>[
                        ['name'=>self::x('Day'),'value'=>$x['dzien']],['name'=>self::x('Computer'),'value'=>$x['komputer']],['name'=>self::x('Active (minutes)'),'value'=>(string)round($x['aktywne']/60)],['name'=>self::x('Idle (minutes)'),'value'=>(string)round($x['bez_ruchu']/60)]]];
                }
            }
        }
        return ['data'=>$items,'done'=>$done];
    }
    /** Usuwanie: wpisy dziennika pracy i logowań tej osoby stają się anonimowe (bez konta i imienia), ustawienia, PIN i ostatnie logowanie znikają. */
    public static function privacy_erase($email,$page=1){
        unset($page);
        $u=get_user_by('email',(string)$email);
        $n=0;
        if($u){
            global $wpdb;
            if(get_option('mgoms_center_desktop_db','')===self::DB_VER)$n=(int)$wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}mgoms_desktop_dziennik SET konto=0, nazwa=%s, cofnal=IF(cofnal=%d,0,cofnal) WHERE konto = %d OR cofnal = %d",'',$u->ID,$u->ID,$u->ID)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- własna tabela dziennika pracy
            foreach([self::OPT_LOG,self::OPT_LOG_IN,self::OPT_LOG_OPS] as $opt){
                $log=get_option($opt,[]);
                if(!is_array($log))continue;
                $ch=false;
                foreach($log as &$e)if(is_array($e)&&((int)($e['k']??0)===$u->ID||(int)($e['u']??0)===$u->ID)){$e['k']=(int)($e['k']??0)===$u->ID?0:$e['k'];$e['u']=(int)($e['u']??0)===$u->ID?0:$e['u'];$ch=true;$n++;}
                unset($e);
                if($ch)update_option($opt,$log,false);
            }
            foreach([self::META_UST,self::META_OST,self::META_PIN] as $m)if(delete_user_meta($u->ID,$m))$n++;
            $n+=self::activity_delete($u->ID);
        }
        return ['items_removed'=>$n>0,'items_retained'=>$u&&self::acc($u)?true:false,'messages'=>$u&&self::acc($u)?[self::x('The employee account stays in the app (an administrator removes it in Settings → Accounts and profiles); its log entries are now anonymous.')]:[],'done'=>true];
    }
    public static function privacy_policy_text(){
        // 1.6.7: akapit o „Danych do wysyłki” (fundament 13: jasno, co widzi komputer z tym uprawnieniem).
        return '<p>'.esc_html(self::x('Computers with the permission "Shipping data" (set by the store owner, only for packing) also show the employee the delivery address, the phone, the note of the buyer and the notes of the order; phones never.')).'</p>'.self::privacy_base_text();
    }
    private static function privacy_base_text(){
        return '<p>'.esc_html(self::x('MG OMS Desktop (employee accounts of the store apps): for each employee the store keeps the name, the profile, the last login and a work log of logins and changes made from the apps (time, computer, action, result). The log is kept for the period set by the administrator (by default 180 days) and then deleted. It contains no data of buyers. Employees can ask for an export or erasure of their data.')).'</p>'.(self::settings()['aktywnosc']||self::activity_rows()?'<p>'.esc_html(self::x('The store also records the activity of employees in the apps (time active and idle per day and computer, logins and logouts with the reason); employees were informed about it in advance. Only the administrator sees it. It is kept as long as the work log.')).'</p>':'');
    }

    /* ===================== Pulpit: karta „Konta pracowników” ===================== */

    private static function back(){ return MGOMS_Center::url().'&tab=apps'; }
    private static function done($msg='saved'){ wp_safe_redirect(self::back().'&mgoms_desktop='.rawurlencode($msg).'#'.self::anchor_of((string)self::post('mgoms_desktop_action'))); exit; }
    /** 1.6.0: zakładka strony „Pracownicy i aplikacje”, do której wraca formularz (profile i prawa, dziennik i ustawienia albo pracownicy). */
    private static function anchor_of($action){
        if(preg_match('/^(profile_|rights|preset|rollout)/',$action))return 'mgoms-profiles';
        if(preg_match('/^(settings|activity_purge)/',$action))return 'mgoms-accounts-settings';
        return 'mgoms-accounts';
    }
    /** Zakładka do otwarcia po zapisie bez przekierowania (błąd, podgląd, hasło, karta); pusta: decyduje adres strony. */
    public static function focus_pane(){
        $a=self::post('mgoms_desktop_action');
        if(!is_string($a)||!self::wants_focus())return '';
        return ['mgoms-profiles'=>'mgoms-pane-profiles','mgoms-accounts-settings'=>'mgoms-pane-log'][self::anchor_of($a)]??'mgoms-pane-accounts';
    }
    private static function post($k){ return isset($_POST[$k])?wp_unslash($_POST[$k]):null; } // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce sprawdza handle_post(); wartości czyszczone przy użyciu
    private static function pstr($k,$max=200){ $v=self::post($k); return is_scalar($v)?self::txt(sanitize_text_field((string)$v),$max):''; }
    private static function pass_from_post(){
        $p=self::post('mgoms_desktop_haslo');
        $p=is_scalar($p)?trim((string)$p):'';
        if($p==='')return wp_generate_password(12,false);
        $len=function_exists('mb_strlen')?mb_strlen($p):strlen($p);
        return $len>=8&&$len<=128?$p:null;
    }
    private static function computers_from_post(){
        if(self::pstr('mgoms_desktop_kompy_wszystkie',2)==='1')return null;
        $known=array_keys(array_filter(MGOMS_Orders_Api_Mobile::devices(),static fn($x)=>MGOMS_Orders_Api_Mobile::kind($x)==='komputer'));
        $picked=self::post('mgoms_desktop_kompy');
        $picked=is_array($picked)?array_map(static fn($v)=>preg_replace('/[^a-f0-9]/','',(string)$v),array_filter($picked,'is_scalar')):[];
        return array_values(array_intersect(array_map('strval',$known),$picked));
    }
    /** Akcje karty (tylko administrator, nonce). Hasło z „Utwórz konto” i „Ustaw hasło” zostaje tylko w pamięci tego żądania. */
    public static function handle_post(){
        if(!isset($_POST['mgoms_desktop_action']))return;
        if(!current_user_can('manage_options'))wp_die(esc_html(self::x('Only an administrator can manage employee accounts.')),403);
        check_admin_referer('mgoms_center_desktop');
        $action=sanitize_key((string)self::post('mgoms_desktop_action'));
        $fail=static function($m){self::$notice=$m;};
        if($action==='activity_purge_preview'||$action==='activity_purge'){
            global $wpdb;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery -- własna tabela aktywności
            $n=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto >= %d",0));
            $last=(int)$wpdb->get_var($wpdb->prepare("SELECT MAX(ost) FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto >= %d",0));
            $token=hash_hmac('sha256','purge|'.$n.'|'.$last.'|'.get_current_user_id(),wp_salt('nonce'));
            if($action==='activity_purge_preview'){
                $names=[];
                foreach((array)$wpdb->get_col($wpdb->prepare("SELECT DISTINCT konto FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto >= %d LIMIT 200",0)) as $k){$u=get_userdata((int)$k);$names[]=$u?$u->display_name:sprintf(self::x('user no. %d (deleted)'),(int)$k);}
                self::$purge_preview=['wiersze'=>$n,'konta'=>$names,'token'=>$token];
                return;
            }
            if(!hash_equals($token,(string)self::post('mgoms_desktop_token')))return $fail('The preview has expired or the settings changed. Open the preview again.');
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}mgoms_desktop_aktywnosc2 WHERE konto >= %d",0));
            // phpcs:enable
            self::log('activity_purge',0,(string)$n);
            self::done();
        }
        if($action==='settings'){
            $old=self::settings();
            $idle=(int)self::pstr('mgoms_desktop_bezczynnosc',4);
            $new=['tryb'=>self::pstr('mgoms_desktop_tryb',10)==='nazwa'?'nazwa':'lista','bezczynnosc'=>in_array($idle,self::IDLE,true)?$idle:30,'wymagaj'=>self::pstr('mgoms_desktop_wymagaj',2)==='1','jedno'=>self::pstr('mgoms_desktop_jedno',2)==='1','dziennik_dni'=>in_array((int)self::pstr('mgoms_desktop_dziennik_dni',4),self::KEEP,true)?(int)self::pstr('mgoms_desktop_dziennik_dni',4):180,'aktywnosc'=>self::pstr('mgoms_desktop_aktywnosc',2)==='1'];
            if($new!==$old){update_option(self::OPT_SET,$new,false);self::log('settings',0,sprintf('%s, %d min, %s, %s',$new['tryb'],$new['bezczynnosc'],$new['wymagaj']?'+':'-',$new['jedno']?'1':'*').($new['aktywnosc']!==($old['aktywnosc']??false)?' · '.self::x($new['aktywnosc']?'activity recording on':'activity recording off'):''));}
            self::done();
        }
        if($action==='add'){
            if(count(self::accounts_list())>=self::MAX_ACCOUNTS)return $fail('Too many accounts.');
            $profil=sanitize_key((string)self::post('mgoms_desktop_profil'));
            if(!isset(self::profiles()[$profil]))return $fail('Choose a profile.');
            $pass=self::pass_from_post();
            if($pass===null)return $fail('The password must have 8 to 128 characters.');
            if(self::pstr('mgoms_desktop_rodzaj',10)==='istniejace'){
                $uid=absint(self::post('mgoms_desktop_user'));
                $user=$uid?get_userdata($uid):false;
                if(!$user)return $fail('Choose an account.');
                if(self::acc($user))return $fail('This account is already in the app.');
            }else{
                $name=self::pstr('mgoms_desktop_nazwa',60);
                if($name==='')return $fail('Enter the name shown in the app.');
                $login=(string)self::post('mgoms_desktop_login');
                if(!is_string($login)||!preg_match('/^[A-Za-z0-9._-]{3,60}\z/',$login))return $fail('Login names: letters, digits, dot, dash and underscore, 3 to 60 characters.');
                $email=sanitize_email((string)self::post('mgoms_desktop_email'));
                if(username_exists($login)||($email!==''&&email_exists($email)))return $fail('This login name or e-mail is already used.');
                if(!get_role(self::ROLE))add_role(self::ROLE,self::x('MG Employee'),[]);
                // Hasło WordPressa losowe i nigdzie niepokazywane: konto i tak nie loguje się do kokpitu (center.php).
                $uid=wp_insert_user(['user_login'=>$login,'user_pass'=>wp_generate_password(32,true,true),'user_email'=>$email,'display_name'=>$name,'first_name'=>$name,'role'=>self::ROLE,'show_admin_bar_front'=>'false']);
                if(is_wp_error($uid))return $fail('Could not save. Try again.');
                $user=get_userdata($uid);
            }
            $a=['profil'=>$profil,'haslo'=>wp_hash_password($pass),'wyl'=>false,'ukryte'=>self::pstr('mgoms_desktop_ukryte',2)==='1','komputery'=>self::computers_from_post(),'ust'=>self::profiles()[$profil]['ustawienia'],'v'=>1,'dodano'=>time(),'kto'=>get_current_user_id(),'ost'=>0];
            if(!self::save_acc((int)$user->ID,$a))return $fail('Could not save. Try again.');
            self::save_ust((int)$user->ID,$a['ust']);
            self::log('added',(int)$user->ID,self::profile_name($profil));
            self::$password=['name'=>$user->display_name,'pass'=>$pass];
            $sel=$a['komputery'];
            $pcs=self::computers();
            self::$created=['name'=>$user->display_name,'login'=>$user->user_login,'profil'=>$profil,'komputery'=>$sel===null?self::x('all computers, also those added later'):($sel?implode(', ',array_map(static fn($i)=>(string)($pcs[$i]['nazwa']??$i),$sel)):self::x('no computer'))];
            // 1.6.0: karta pracownika od razu w kreatorze (krok 3), do wydruku w kroku 5.
            if(self::pstr('mgoms_desktop_karta',2)==='1'){
                $code=self::new_card_code();
                $a['karta']=hash('sha256',$code);
                self::save_acc((int)$user->ID,$a);
                self::log('card',(int)$user->ID);
                self::$card=['name'=>$user->display_name,'profil'=>$profil,'code'=>$code];
            }
            self::$notice_ok=true;
            return;
        }
        $uid=absint(self::post('mgoms_desktop_id'));
        $user=$uid?get_userdata($uid):false;
        $a=$user?self::acc($user):null;
        if(in_array($action,['edit','password','remove','card','card_revoke'],true)&&!$a)return $fail('This account no longer exists.');
        if($action==='card'){
            // Nowa karta: poprzednia przestaje działać; w bazie tylko skrót kodu, kod widać raz (do wydruku).
            $code=self::new_card_code();
            $a['karta']=hash('sha256',$code);
            self::save_acc($uid,$a);
            self::log('card',$uid);
            self::$card=['name'=>$user->display_name,'profil'=>$a['profil'],'code'=>$code];
            return;
        }
        if($action==='card_revoke'){
            unset($a['karta']);
            self::save_acc($uid,$a);
            delete_user_meta($uid,self::META_PIN);
            self::pin_fails($uid,false);
            self::log('card_revoke',$uid);
            self::done();
        }
        if($action==='edit'){
            $profil=sanitize_key((string)self::post('mgoms_desktop_profil'));
            if(!isset(self::profiles()[$profil]))return $fail('Choose a profile.');
            $new=$a;
            $new['profil']=$profil;
            $new['ukryte']=self::pstr('mgoms_desktop_ukryte',2)==='1';
            $new['wyl']=self::pstr('mgoms_desktop_wyl',2)==='1';
            $new['komputery']=self::computers_from_post();
            if($new!==$a){
                // Zmiana profilu, komputerów albo wyłączenie kończy sesje od razu.
                if($new['profil']!==$a['profil']||$new['wyl']!==!empty($a['wyl'])||$new['komputery']!==($a['komputery']??null)){$new['v']=(int)($a['v']??0)+1;self::end_sessions($uid);}
                if($new['profil']!==$a['profil'])self::save_ust($uid,self::profiles()[$profil]['ustawienia']);
                self::save_acc($uid,$new);
                $parts=[self::profile_name($profil)];
                if($new['wyl'])$parts[]=self::x('disabled');
                if($new['ukryte'])$parts[]=self::x('hidden on the login list');
                self::log('changed',$uid,implode(', ',$parts));
            }
            self::done();
        }
        if($action==='password'){
            $pass=self::pass_from_post();
            if($pass===null)return $fail('The password must have 8 to 128 characters.');
            $a['haslo']=wp_hash_password($pass);
            $a['v']=(int)($a['v']??0)+1;
            self::save_acc($uid,$a);
            delete_user_meta($uid,self::META_PIN); // nowe hasło (np. zgubione dane): PIN ustawia się od nowa
            self::pin_fails($uid,false);
            self::end_sessions($uid);
            self::unblock($uid); // 1.6.10: nowe hasło działa od razu, także po blokadzie za błędne próby
            self::log('password',$uid);
            self::$password=['name'=>$user->display_name,'pass'=>$pass];
            self::$notice_ok=true;
            return;
        }
        if($action==='remove'){
            delete_user_meta($uid,self::META);
            delete_user_meta($uid,self::META_UST);
            delete_user_meta($uid,self::META_OST);
            delete_user_meta($uid,self::META_PIN);
            self::pin_fails($uid,false);
            self::end_sessions($uid);
            self::activity_delete($uid);
            self::log('removed',$uid);
            self::done();
        }
        if(in_array($action,['profile_copy','profile_rename','profile_delete_preview','profile_delete'],true)){
            $all=self::profiles();
            $id=sanitize_key((string)self::post('mgoms_desktop_profil'));
            if(!isset($all[$id]))return $fail('Choose a profile.');
            $p=get_option(self::OPT_PROFILES,[]);
            $p=is_array($p)?$p:[];
            if($action==='profile_copy'||$action==='profile_rename'){
                $name=self::pstr('mgoms_desktop_nazwa_profilu',40);
                if($name==='')return $fail('Enter the name of the profile.');
                foreach($all as $oid=>$op)if($oid!==($action==='profile_rename'?$id:'')&&mb_strtolower($op['nazwa'])===mb_strtolower($name))return $fail('A profile with this name already exists.');
                if($action==='profile_copy'){
                    if(count(array_filter($all,static fn($x)=>$x['wlasny']))>=self::MAX_OWN_PROFILES)return $fail('Too many own profiles.');
                    do{$new='w_'.bin2hex(random_bytes(4));}while(isset($all[$new]));
                    $p[$new]=['nazwa'=>$name,'baza'=>$all[$id]['baza'],'prawa'=>$all[$id]['prawa'],'ustawienia'=>$all[$id]['ustawienia'],'w'=>2];
                    update_option(self::OPT_PROFILES,$p,false);
                    self::log('profile_add',0,$name.' ← '.$all[$id]['nazwa']);
                    self::done();
                }
                if(!$all[$id]['wlasny'])return $fail('Only own profiles can be renamed or deleted.');
                $p[$id]['nazwa']=$name;
                update_option(self::OPT_PROFILES,$p,false);
                self::log('profile_rename',0,$all[$id]['nazwa'].' → '.$name);
                self::done();
            }
            if(!$all[$id]['wlasny'])return $fail('Only own profiles can be renamed or deleted.');
            $list=array_filter(self::accounts_list(),static fn($x)=>$x['acc']['profil']===$id);
            $cel=sanitize_key((string)self::post('mgoms_desktop_cel'));
            if($list&&(!isset($all[$cel])||$cel===$id))return $fail('Choose the profile for the accounts.');
            $token=hash_hmac('sha256','del|'.$id.'|'.$cel.'|'.implode(',',array_keys($list)).'|'.get_current_user_id(),wp_salt('nonce'));
            if($action==='profile_delete_preview'){self::$del_preview=['profil'=>$id,'cel'=>$cel,'konta'=>$list,'token'=>$token];return;}
            if($list&&!hash_equals($token,(string)self::post('mgoms_desktop_token')))return $fail('The preview has expired or the settings changed. Open the preview again.');
            foreach($list as $u=>$x){
                // Jak zmiana profilu w „Zmień”: nowa wersja konta kończy jego sesje, ustawienia z nowego profilu.
                $acc=$x['acc'];
                $acc['profil']=$cel;
                $acc['v']=(int)($acc['v']??0)+1;
                self::save_acc($u,$acc);
                self::save_ust($u,$all[$cel]['ustawienia']);
                self::end_sessions($u);
                self::log('changed',$u,$all[$cel]['nazwa']);
            }
            unset($p[$id]);
            update_option(self::OPT_PROFILES,$p,false);
            self::log('profile_delete',0,$all[$id]['nazwa'].($list?' → '.$all[$cel]['nazwa']:''));
            self::done();
        }
        if($action==='rights'){
            $p=get_option(self::OPT_PROFILES,[]);
            $p=is_array($p)?$p:[];
            $cur=self::profiles();
            $changed=false;
            foreach(array_keys(self::profiles()) as $id){
                $picked=self::post('mgoms_desktop_prawa_'.$id);
                $picked=is_array($picked)?array_values(array_intersect(array_keys(self::RIGHTS),array_map('sanitize_key',array_filter($picked,'is_scalar')))):[];
                if($picked!==$cur[$id]['prawa']){$p[$id]['prawa']=$picked;$p[$id]['w']=2;$changed=true;self::log('rights',0,self::profile_name($id).': '.implode(', ',$picked));}
            }
            if($changed){update_option(self::OPT_PROFILES,$p,false);self::rights_changed();}
            self::done();
        }
        if($action==='preset'){
            $id=sanitize_key((string)self::post('mgoms_desktop_profil'));
            if(!isset(self::profiles()[$id]))return $fail('Choose a profile.');
            $in=['start'=>self::pstr('mgoms_desktop_start',20),'tekst'=>(int)self::pstr('mgoms_desktop_tekst',4)];
            foreach(self::BOOLS as $k)$in[$k]=self::pstr('mgoms_desktop_'.$k,2)==='1';
            $p=get_option(self::OPT_PROFILES,[]);
            $p=is_array($p)?$p:[];
            $cur=self::profiles()[$id]['ustawienia'];
            $new=self::clean_settings($in,$cur);
            if($new!==$cur){$p[$id]['ustawienia']=$new;update_option(self::OPT_PROFILES,$p,false);self::log('preset',0,self::profile_name($id));}
            self::done();
        }
        if($action==='rollout_preview'||$action==='rollout'){
            $id=sanitize_key((string)self::post('mgoms_desktop_profil'));
            if(!isset(self::profiles()[$id]))return $fail('Choose a profile.');
            $preset=self::profiles()[$id]['ustawienia'];
            $list=array_filter(self::accounts_list(),static fn($x)=>$x['acc']['profil']===$id);
            $token=hash_hmac('sha256',$id.'|'.wp_json_encode($preset).'|'.implode(',',array_keys($list)).'|'.get_current_user_id(),wp_salt('nonce'));
            if($action==='rollout_preview'){self::$preview=['profil'=>$id,'konta'=>$list,'token'=>$token];return;}
            if(!hash_equals($token,(string)self::post('mgoms_desktop_token'))||!$list)return $fail('The preview has expired or the settings changed. Open the preview again.');
            $undo=[];
            foreach($list as $u=>$x){
                $old=is_array($x['acc']['ust']??null)?$x['acc']['ust']:[];
                // Menu i powiadomienia ustawione przez pracownika zostają: zestaw profilu ich nie ma. Motyw (1.6.1) to wybór pracownika: zostaje jego.
                $new=self::clean_settings($preset,$old);
                if(isset($old['motyw']))$new['motyw']=$old['motyw'];
                self::save_ust($u,$new);
                $undo[$u]=['old'=>$old,'new'=>md5((string)wp_json_encode($new))];
            }
            update_option(self::OPT_ROLLOUT,['profil'=>$id,'t'=>time(),'konta'=>$undo],false);
            self::log('rollout',0,self::profile_name($id).': '.count($undo));
            self::done('sent'.count($undo));
        }
        if($action==='rollout_undo'){
            $r=get_option(self::OPT_ROLLOUT,[]);
            if(!is_array($r)||empty($r['konta']))return $fail('Nothing to undo.');
            $n=0;
            foreach((array)$r['konta'] as $u=>$x){
                $acc=self::acc((int)$u);
                if(!$acc||md5((string)wp_json_encode($acc['ust']??[]))!==(string)($x['new']??''))continue;
                self::save_ust((int)$u,is_array($x['old']??null)?$x['old']:[]);
                $n++;
            }
            delete_option(self::OPT_ROLLOUT);
            self::log('undo',0,(string)$n);
            self::done('undone'.$n);
        }
    }
    /** Zmiana praw profili: sesje zostają, ale prawa liczą się przy każdym żądaniu od nowa (nic do zrobienia; miejsce na przyszłe pamięci). */
    private static function rights_changed(){ delete_transient('mgoms_dk_panel_z'); }
    private static function fmt($t){ return $t?wp_date(get_option('date_format').' '.get_option('time_format'),(int)$t):self::x('never'); }
    private static function computers(){ return array_filter(MGOMS_Orders_Api_Mobile::devices(),static fn($x)=>MGOMS_Orders_Api_Mobile::kind($x)==='komputer'); }
    private static function computers_fields($sel){
        $pcs=self::computers();
        echo '<fieldset class="mgoms-option"><legend><strong>'.esc_html(self::x('Computers this account may use')).'</strong></legend>';
        echo '<label class="mgoms-radio"><input type="radio" name="mgoms_desktop_kompy_wszystkie" value="1"'.checked($sel===null,true,false).'> '.esc_html(self::x('All computers, also those added later')).'</label>';
        echo '<label class="mgoms-radio"><input type="radio" name="mgoms_desktop_kompy_wszystkie" value="0"'.checked($sel!==null,true,false).'> '.esc_html(self::x('Only the selected computers')).'</label>';
        foreach($pcs as $id=>$pc)echo '<label class="mgoms-radio"><input type="checkbox" name="mgoms_desktop_kompy[]" value="'.esc_attr((string)$id).'"'.checked($sel===null||in_array((string)$id,(array)$sel,true),true,false).'> '.esc_html((string)($pc['nazwa']??$id)).'</label>';
        echo '</fieldset>';
    }
    private static function profile_select($cur){
        echo '<select name="mgoms_desktop_profil" required>';
        foreach(self::profiles() as $id=>$pp)echo '<option value="'.esc_attr($id).'"'.selected($cur,$id,false).'>'.esc_html($pp['nazwa']).'</option>';
        echo '</select>';
    }
    private static function form_open($action,$anchor=''){
        echo '<form method="post" action="'.esc_url(self::back().'#'.($anchor!==''?$anchor:self::anchor_of($action))).'">';
        wp_nonce_field('mgoms_center_desktop');
        echo '<input type="hidden" name="mgoms_desktop_action" value="'.esc_attr($action).'">';
    }
    /** Karta „Konta pracowników” w zakładce Ustawienia (tylko administrator). */
    /** Cała karta kont (zgodność: testy i stare wywołania); od 1.6.0 części są w zakładkach strony „Pracownicy i aplikacje”. */
    public static function card(){
        self::notices();
        self::card_accounts();
        self::card_profiles();
        self::card_settings();
    }
    /** Komunikaty po zapisie (nad zakładkami strony). */
    public static function notices(){
        if(!current_user_can('manage_options'))return;
        $set=self::settings();
        $accounts=self::accounts_list();
        $msg=isset($_GET['mgoms_desktop'])?sanitize_key(wp_unslash($_GET['mgoms_desktop'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko komunikat po przekierowaniu z zapisu
        if($msg==='saved')echo '<div class="notice notice-success inline"><p>'.esc_html(self::x('Saved.')).'</p></div>';
        if(preg_match('/^sent(\d+)\z/',$msg,$m))echo '<div class="notice notice-success inline"><p>'.esc_html(sprintf(self::x('Sent to %d accounts.'),(int)$m[1])).'</p></div>';
        if(preg_match('/^undone(\d+)\z/',$msg,$m))echo '<div class="notice notice-success inline"><p>'.esc_html(sprintf(self::x('Undone for %d accounts.'),(int)$m[1])).'</p></div>';
        if(self::$notice!=='')echo '<div class="notice notice-error inline"><p>'.esc_html(self::x(self::$notice)).'</p></div>';
        if($accounts&&!$set['wymagaj'])echo '<div class="notice notice-warning inline"><p>'.esc_html(self::x('Accounts exist, but computers do not require a login yet: a computer without a logged-in employee sees everything it is allowed to see.')).'</p></div>';
    }
    /** Kolor profilu na kartach pracowników i w kreatorze (gotowe profile: stałe kolory, własne: róż). */
    private static function prof_color($id){
        $p=self::profiles();
        if(!empty($p[$id]['wlasny']))return '#be185d';
        return ['administrator'=>'#0b2d4a','kierownik'=>'#7c3aed','magazynier'=>'#0f766e','ecommerce'=>'#d97706'][self::profile_base($id)]??'#64748b';
    }
    private static function prof_icon($id){
        $p=self::profiles();
        if(!empty($p[$id]['wlasny']))return '⭐';
        return ['administrator'=>'🛡','kierownik'=>'📋','magazynier'=>'📦','ecommerce'=>'🛒'][self::profile_base($id)]??'👤';
    }
    private static function initials($name){
        $out='';
        foreach(preg_split('/[\s_.\-]+/u',trim((string)$name))?:[] as $w)if($w!==''&&mb_strlen($out)<2)$out.=function_exists('mb_strtoupper')?mb_strtoupper(mb_substr($w,0,1)):strtoupper(mb_substr($w,0,1));
        return $out!==''?$out:'?';
    }
    /** Krótkie znaczki praw profilu (niebieskie odczyt, czerwone zapis) do kart profili w kreatorze. */
    private static function rights_pills($rights){
        $short=['zamowienia'=>'orders','kwoty'=>'amounts','dane_kupujacych'=>'buyers','dane_wysylki'=>'shipping data','statystyki'=>'statistics','produkty'=>'products','kompletacja'=>'pick list','stan'=>'store status','pulpit'=>'modules','zespol'=>'team','dziennik_zespolu'=>'work log','aktywnosc_zespolu'=>'activity',
            'pakowanie'=>'packing','przejmowanie'=>'take over','zamowienia_zmiana'=>'order changes','produkty_zmiana'=>'product changes','ceny'=>'prices','oferty'=>'offers','tresci'=>'content'];
        $read=array_values(array_diff($rights,self::WRITE));
        $write=array_values(array_intersect($rights,self::WRITE));
        $all_read=!array_diff(array_diff(array_keys(self::RIGHTS),self::WRITE),$read);
        $all_write=!array_diff(self::WRITE,$write);
        $out='';
        if($all_read)$out.='<span class="mgoms-pill is-read">👁 '.esc_html(self::x('everything')).'</span>';
        else foreach(array_slice($read,0,3) as $r)$out.='<span class="mgoms-pill is-read">👁 '.esc_html(self::x($short[$r]??$r)).'</span>';
        if(!$all_read&&count($read)>3)$out.='<span class="mgoms-pill is-read">+'.esc_html((string)(count($read)-3)).'</span>';
        if($all_write)$out.='<span class="mgoms-pill is-write">✎ '.esc_html(self::x('everything')).'</span>';
        else foreach(array_slice($write,0,3) as $r)$out.='<span class="mgoms-pill is-write">✎ '.esc_html(self::x($short[$r]??$r)).'</span>';
        if(!$all_write&&count($write)>3)$out.='<span class="mgoms-pill is-write">+'.esc_html((string)(count($write)-3)).'</span>';
        if(!$write)$out.='<span class="mgoms-pill">'.esc_html(self::x('no changes')).'</span>';
        return $out;
    }
    /** Pole formularza kreatora odtworzone po błędzie zapisu (to samo żądanie). */
    private static function back_val($k){
        if(self::$notice===''||self::post('mgoms_desktop_action')!=='add')return '';
        $v=self::post($k);
        return is_scalar($v)?(string)$v:'';
    }
    /**
     * 1.6.0 (makieta zaakceptowana przez właściciela 28.11.2026: „Tak, buduj”): pracownicy jako karty (inicjały w kolorze profilu, stan, karta, komputery,
     * „Zarządzaj ▾”), wyszukiwarka i kreator „Dodaj pracownika” w 5 krokach z numerami (kto to jest, profil, logowanie, komputery, gotowe).
     * Bez JavaScriptu kroki kreatora są widoczne jeden pod drugim, a formularz działa tak samo.
     */
    public static function card_accounts(){
        if(!current_user_can('manage_options'))return;
        $set=self::settings();
        $accounts=self::accounts_list();
        $profiles=self::profiles();
        $pcs=self::computers();
        echo '<div class="mgoms-accounts" id="mgoms-accounts">';
        if(self::$card&&!self::$created){
            $c=self::$card;
            $svg=wp_kses(self::barcode_svg($c['code']),['svg'=>['xmlns'=>true,'width'=>true,'height'=>true,'viewbox'=>true,'role'=>true,'aria-label'=>true],'rect'=>['x'=>true,'y'=>true,'width'=>true,'height'=>true,'fill'=>true],'g'=>['fill'=>true]]);
            echo '<div class="notice notice-success inline"><p>'.esc_html(self::x('The card is ready. Print this page (Ctrl+P): only the card is printed. The previous card of this account no longer works. The employee sets the PIN in the app after logging in with the password.')).'</p></div>';
            echo '<div class="mgoms-accounts-cardprint"><strong class="mgoms-accounts-cardname">'.esc_html($c['name']).'</strong><span>'.esc_html(self::profile_name($c['profil'])).' · MG OMS Desktop</span>'.$svg.'<code>'.esc_html($c['code']).'</code></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $svg: wp_kses z listą znaczników SVG
            self::$card=null;
        }
        if(self::$password&&!self::$created){
            echo '<div class="notice notice-success inline mgoms-accounts-pass"><p><strong>'.esc_html(sprintf(self::x('Password of %s for the app:'),self::$password['name'])).'</strong> <code>'.esc_html(self::$password['pass']).'</code></p><p>'.esc_html(self::x('Shown only once. Give it to the employee personally.')).'</p></div>';
            self::$password=null;
        }
        // Krok 5 kreatora: konto utworzone (hasło i karta tylko w tym żądaniu).
        if(self::$created){
            $c=self::$created;
            echo '<section class="mgoms-wiz is-done" id="mgoms-wiz-done" role="status">';
            self::wiz_steps(5,true);
            echo '<div class="mgoms-wiz-body"><h3 class="mgoms-wiz-ok">✓ '.esc_html(sprintf(self::x('The account of %s is ready'),$c['name'])).'</h3><p class="mgoms-muted">'.esc_html(self::x('Give the password and the card personally. The password is shown only now.')).'</p><div class="mgoms-wiz-done">';
            echo '<div><ul class="mgoms-wiz-sum"><li><span>'.esc_html(self::x('Name')).'</span><b>'.esc_html($c['name']).'</b> <code>'.esc_html($c['login']).'</code></li><li><span>'.esc_html(self::x('Profile')).'</span><span class="mgoms-emp-prof" style="--prof:'.esc_attr(self::prof_color($c['profil'])).'">'.esc_html(self::profile_name($c['profil'])).'</span></li><li><span>'.esc_html(self::x('Computers')).'</span>'.esc_html($c['komputery']).'</li>';
            if(self::$password)echo '<li><span>'.esc_html(self::x('App password')).'</span><input type="text" readonly id="mgoms-new-pass" class="mgoms-wiz-pass" value="'.esc_attr(self::$password['pass']).'"></li>';
            echo '</ul><p class="mgoms-wiz-btns">'.(self::$password?'<button type="button" class="button" data-mgoms-copy="mgoms-new-pass" data-done="'.esc_attr(self::x('Copied')).'">📋 '.esc_html(self::x('Copy the password')).'</button> ':'').'<button type="button" class="button" data-mgoms-add>＋ '.esc_html(self::x('Add another employee')).'</button> <a class="button button-primary" href="'.esc_url(self::back().'#mgoms-pane-accounts').'">'.esc_html(self::x('Go to the list')).'</a></p></div>';
            if(self::$card){
                $k=self::$card;
                $svg=wp_kses(self::barcode_svg($k['code']),['svg'=>['xmlns'=>true,'width'=>true,'height'=>true,'viewbox'=>true,'role'=>true,'aria-label'=>true],'rect'=>['x'=>true,'y'=>true,'width'=>true,'height'=>true,'fill'=>true],'g'=>['fill'=>true]]);
                echo '<div class="mgoms-accounts-cardprint"><strong class="mgoms-accounts-cardname">'.esc_html($k['name']).'</strong><span>'.esc_html(self::profile_name($k['profil'])).' · MG OMS Desktop</span>'.$svg.'<code>'.esc_html($k['code']).'</code><button type="button" class="button button-primary mgoms-noprint" onclick="window.print()">🖨 '.esc_html(self::x('Print the card')).'</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $svg: wp_kses z listą znaczników SVG
                self::$card=null;
            }
            echo '</div></div></section>';
            self::$created=null;
            self::$password=null;
        }
        // Lista pracowników (1.7.0, makieta zaakceptowana 05.12.2026): nagłówek sekcji, kafelki stanu, filtry i wiersze na pełną szerokość.
        $now=time();
        $online=[];
        $idle=$set['bezczynnosc']*MINUTE_IN_SECONDS;
        foreach(MGOMS_Orders_Api_Mobile::unpack(MGOMS_Orders_Api_Mobile::raw(self::OPT_SESSIONS)) as $ss){
            if(!is_array($ss)||isset($ss['gdzie'])||$now-(int)($ss['t']??0)>self::TTL||$now-(int)($ss['w']??0)>$idle)continue;
            $online[(int)($ss['u']??0)]=(string)($pcs[(string)($ss['k']??'')]['nazwa']??'');
        }
        $n_on=0;$n_off=0;$n_nopin=0;
        foreach($accounts as $uid=>$x){
            if(!empty($x['acc']['wyl']))$n_off++;else $n_on++;
            if(!empty($x['acc']['karta'])&&(string)get_user_meta($uid,self::META_PIN,true)==='')$n_nopin++;
        }
        echo MGOMS_Center::section_head('people',self::x('Employees'),self::x('Accounts for the MG OMS Desktop app: each has a profile, a password or a card with a PIN, and a list of computers.'),'<button type="button" class="button button-primary mgoms-emp-addbtn" data-mgoms-add>'.MGOMS_Center::svg('plus',16).' '.esc_html(self::x('Add employee')).'</button>'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- section_head escapuje tekst, przycisk ze stałych i esc_html
        if(!$accounts)echo '<div class="mgoms-emp-empty"><div aria-hidden="true">👥</div><b>'.esc_html(self::x('No employees yet.')).'</b><p class="mgoms-muted">'.esc_html(self::x('Add the first employee: the wizard takes 5 short steps and prints the card.')).'</p></div>';
        else{
            $tile=static fn($ico,$cls,$label,$n,$f='')=>'<'.($f!==''?'button type="button" data-mgoms-emp-tile="'.esc_attr($f).'"':'div').' class="mgoms-stat'.($f==='all'?' is-on':'').'"><span class="mgoms-stat-ico '.esc_attr($cls).'">'.MGOMS_Center::svg($ico).'</span><span><small>'.esc_html(self::x($label)).'</small><b>'.esc_html((string)$n).'</b></span></'.($f!==''?'button':'div').'>';
            echo '<div class="mgoms-stats">'.$tile('person','is-teal','All',count($accounts),'all').$tile('check','is-ok','Active',$n_on,'on').$tile('computer','is-vio','Working now',count(array_intersect_key($online,$accounts))).$tile('card','is-amb','Card without PIN',$n_nopin).$tile('off','is-err','Disabled',$n_off,'off').'</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $tile: esc_html/esc_attr i stałe SVG
            echo '<div class="mgoms-filters"><label class="mgoms-field mgoms-field-search">'.MGOMS_Center::svg('search',16).'<input type="search" class="mgoms-emp-search" placeholder="'.esc_attr(self::x('Search employee…')).'" aria-label="'.esc_attr(self::x('Search employee…')).'" data-mgoms-emp-search></label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ikona to stały SVG
            echo '<div class="mgoms-segs" role="group" aria-label="'.esc_attr(self::x('State')).'"><button type="button" class="is-on" data-mgoms-emp-state="all">'.esc_html(self::x('All')).' <em>'.esc_html((string)count($accounts)).'</em></button><button type="button" data-mgoms-emp-state="on">'.esc_html(self::x('Active')).' <em>'.esc_html((string)$n_on).'</em></button><button type="button" data-mgoms-emp-state="off">'.esc_html(self::x('Disabled')).' <em>'.esc_html((string)$n_off).'</em></button></div>';
            echo '<label class="mgoms-field"><span class="screen-reader-text">'.esc_html(self::x('Profile')).'</span><select data-mgoms-emp-prof><option value="">'.esc_html(self::x('Every profile')).'</option>';
            foreach($profiles as $pid=>$pp)echo '<option value="'.esc_attr((string)$pid).'">'.esc_html(self::profile_name((string)$pid)).'</option>';
            echo '</select></label></div>';
            echo '<div class="mgoms-emps"><div class="mgoms-emp-head" aria-hidden="true"><span>'.esc_html(self::x('Employee')).'</span><span>'.esc_html(self::x('Profile')).'</span><span>'.esc_html(self::x('Login')).'</span><span>'.esc_html(self::x('Computers')).'</span><span>'.esc_html(self::x('Last')).'</span><span></span></div>';
            foreach($accounts as $uid=>$x){
                $u=$x['user'];$a=$x['acc'];
                $off=!empty($a['wyl']);
                $sel=$a['komputery']??null;
                $pc_txt=$sel===null?self::x('All'):($sel?implode(', ',array_map(static fn($i)=>(string)($pcs[$i]['nazwa']??$i),$sel)):self::x('no computer'));
                $color=self::prof_color($a['profil']);
                $last=(int)($a['ost']??0);
                $pin=(string)get_user_meta($uid,self::META_PIN,true)!=='';
                $low=function_exists('mb_strtolower')?'mb_strtolower':'strtolower';
                echo '<article class="mgoms-emp'.($off?' is-off':'').'" style="--prof:'.esc_attr($color).'" data-mgoms-emp="'.esc_attr($low($u->display_name.' '.$u->user_login.' '.self::profile_name($a['profil'])).' ~'.($off?'off':'on').' ~p-'.$a['profil']).'">';
                echo '<div class="mgoms-emp-who"><div class="mgoms-emp-av" aria-hidden="true">'.esc_html(self::initials($u->display_name)).'</div>'.(isset($online[$uid])?'<i class="mgoms-emp-live" title="'.esc_attr(self::x('Working now')).'"></i>':'').'<div class="mgoms-emp-name"><h4>'.esc_html($u->display_name).'</h4><code>'.esc_html($u->user_login).'</code></div></div>';
                echo '<div class="mgoms-emp-c"><span class="mgoms-emp-prof" style="--prof:'.esc_attr($color).'">'.esc_html(self::prof_icon($a['profil']).' '.self::profile_name($a['profil'])).'</span></div>';
                echo '<div class="mgoms-emp-c mgoms-emp-pills"><span class="mgoms-pill">🔑 '.esc_html(self::x('password')).'</span>';
                if(!empty($a['karta']))echo '<span class="mgoms-pill '.($pin?'is-ok':'is-warn').'">🪪 '.esc_html(self::x($pin?'card + PIN':'card without PIN')).'</span>';
                if($off)echo '<span class="mgoms-pill is-write">● '.esc_html(self::x('disabled')).'</span>';
                if(!self::is_worker($u))echo '<span class="mgoms-pill">🔑 '.esc_html(self::x('WordPress account')).'</span>';
                echo '</div><div class="mgoms-emp-c"><b>'.esc_html($pc_txt).'</b>'.(!empty($a['ukryte'])?'<span>'.esc_html(self::x('hidden on the login list')).'</span>':'').'</div>';
                echo '<div class="mgoms-emp-c">'.(isset($online[$uid])?'<b class="is-live">'.esc_html(self::x('now')).'</b><span>'.esc_html($online[$uid]).'</span>':'<b>'.esc_html($last?self::fmt($last):self::x('never logged in')).'</b>').'</div>';
                echo '<div class="mgoms-emp-side">';
                echo '<details class="mgoms-emp-menu"><summary class="button">'.esc_html(self::x('Manage')).' ▾</summary><div class="mgoms-emp-pop">';
                echo '<details class="mgoms-phones-edit"><summary>'.esc_html(self::x('Profile, computers and state')).'</summary>';
                self::form_open('edit');
                echo '<input type="hidden" name="mgoms_desktop_id" value="'.esc_attr((string)$uid).'"><p><label>'.esc_html(self::x('Profile')).' ';
                self::profile_select($a['profil']);
                echo '</label></p><p><label><input type="checkbox" name="mgoms_desktop_ukryte" value="1"'.checked(!empty($a['ukryte']),true,false).'> '.esc_html(self::x('Hide on the login list')).'</label></p><p><label><input type="checkbox" name="mgoms_desktop_wyl" value="1"'.checked($off,true,false).'> '.esc_html(self::x('Disable the account (the employee cannot log in, nothing is deleted)')).'</label></p>';
                self::computers_fields($sel);
                echo '<p><button class="button button-primary">'.esc_html(self::x('Save')).'</button></p></form></details>';
                echo '<details class="mgoms-phones-edit"><summary>'.esc_html(self::x('New app password')).'</summary>';
                self::form_open('password');
                echo '<input type="hidden" name="mgoms_desktop_id" value="'.esc_attr((string)$uid).'"><p><input type="password" name="mgoms_desktop_haslo" autocomplete="new-password" maxlength="128" class="regular-text"><br><span class="mgoms-muted">'.esc_html(self::x('Leave empty to generate a password.')).'</span></p><p><button class="button">'.esc_html(self::x('Set password')).'</button></p></form></details>';
                self::form_open('card');
                echo '<input type="hidden" name="mgoms_desktop_id" value="'.esc_attr((string)$uid).'"><p><button class="button-link">🪪 '.esc_html(self::x(!empty($a['karta'])?'Print a new card':'Print the card')).'</button></p></form>';
                if(!empty($a['karta'])){
                    echo '<details class="mgoms-phones-revoke"><summary>'.esc_html(self::x('Revoke the card')).'</summary>';
                    self::form_open('card_revoke');
                    echo '<input type="hidden" name="mgoms_desktop_id" value="'.esc_attr((string)$uid).'"><p>'.esc_html(self::x('The card and its PIN stop working immediately. The employee still logs in with the password.')).'</p><button class="button button-link-delete">'.esc_html(self::x('Yes, revoke the card')).'</button></form></details>';
                }
                echo '<details class="mgoms-phones-revoke"><summary>'.esc_html(self::x('Remove from the app')).'</summary>';
                self::form_open('remove');
                echo '<input type="hidden" name="mgoms_desktop_id" value="'.esc_attr((string)$uid).'"><p>'.esc_html(self::x('The account can no longer log in to the app and its sessions end. The WordPress user stays (delete it in Users if needed).')).'</p><button class="button button-link-delete">'.esc_html(self::x('Yes, remove from the app')).'</button></form></details>';
                echo '</div></details></div></article>';
            }
            echo '</div><p class="mgoms-emp-none mgoms-muted" hidden>'.esc_html(self::x('No employee matches the search.')).'</p>';
        }
        self::wizard($accounts,$profiles);
        echo '</div>';
        self::script();
    }
    /** Pasek kroków kreatora: $cur = bieżący krok (1–5), $all_done = wszystkie wcześniejsze z ✓. */
    private static function wiz_steps($cur,$all_done=false){
        $names=[1=>'Who it is',2=>'Profile',3=>'Login',4=>'Computers',5=>'Done'];
        echo '<ol class="mgoms-wiz-steps">';
        foreach($names as $n=>$l){
            $state=$n<$cur||($all_done&&$n<5)?'is-done':($n===$cur?'is-cur':'');
            echo '<li class="'.esc_attr($state).'" data-wiz-dot="'.esc_attr((string)$n).'"><span class="mgoms-wiz-num">'.($state==='is-done'?'✓':esc_html((string)$n)).'</span>'.esc_html(self::x($l)).'</li>';
        }
        echo '</ol>';
    }
    /** Kreator „Dodaj pracownika”: jeden formularz (akcja add), kroki 1–4 przełączane skryptem; po błędzie zapisu otwarty z wpisanymi wartościami. */
    private static function wizard($accounts,$profiles){
        $err=self::$notice!==''&&self::post('mgoms_desktop_action')==='add';
        $rodzaj=self::back_val('mgoms_desktop_rodzaj')==='istniejace'?'istniejace':'nowe';
        $prof=self::back_val('mgoms_desktop_profil');
        $prof=isset($profiles[$prof])?$prof:'magazynier';
        echo '<section class="mgoms-wiz" id="mgoms-wiz" data-mgoms-wiz'.($err?' data-open="1"':'').'><header class="mgoms-wiz-head"><h3>＋ '.esc_html(self::x('Add employee')).'</h3><button type="button" class="button-link" data-wiz-close>'.esc_html(self::x('Cancel')).'</button></header>';
        self::wiz_steps(1);
        self::form_open('add');
        // Krok 1: kto to jest
        echo '<div class="mgoms-wiz-step" data-wiz-step="1"><div class="mgoms-wiz-body"><h3>'.esc_html(self::x('Who is it?')).'</h3><p class="mgoms-muted">'.esc_html(self::x('A new account works only in the MG OMS apps: it cannot enter the WordPress dashboard.')).'</p>';
        echo '<div class="mgoms-wiz-tiles"><label class="mgoms-wiz-tile"><input type="radio" name="mgoms_desktop_rodzaj" value="nowe"'.checked($rodzaj,'nowe',false).'><b>👤 '.esc_html(self::x('New employee')).'</b><span>'.esc_html(self::x('Most often: a person in the warehouse or in sales')).'</span></label><label class="mgoms-wiz-tile"><input type="radio" name="mgoms_desktop_rodzaj" value="istniejace"'.checked($rodzaj,'istniejace',false).'><b>🔑 '.esc_html(self::x('Existing WordPress account')).'</b><span>'.esc_html(self::x('For example your own account of the owner')).'</span></label></div>';
        echo '<div class="mgoms-wiz-fields" data-wiz-for="nowe"><label>'.esc_html(self::x('Name shown in the app')).'<input type="text" name="mgoms_desktop_nazwa" maxlength="60" value="'.esc_attr(self::back_val('mgoms_desktop_nazwa')).'" data-wiz-name></label><label>'.esc_html(self::x('Login name')).'<input type="text" name="mgoms_desktop_login" maxlength="60" pattern="[A-Za-z0-9._\-]{3,60}" autocomplete="off" value="'.esc_attr(self::back_val('mgoms_desktop_login')).'" data-wiz-login><small class="mgoms-muted">'.esc_html(self::x('Suggested from the name; letters, digits, dot, dash.')).'</small></label><label>'.esc_html(self::x('E-mail (optional)')).'<input type="email" name="mgoms_desktop_email" autocomplete="off" value="'.esc_attr(self::back_val('mgoms_desktop_email')).'"></label></div>';
        echo '<div class="mgoms-wiz-fields" data-wiz-for="istniejace"><label>'.esc_html(self::x('Existing WordPress account')).'<select name="mgoms_desktop_user"><option value="">'.esc_html(self::x('Choose…')).'</option>';
        foreach(get_users(['capability__in'=>['edit_shop_orders','manage_woocommerce','manage_options'],'number'=>100,'orderby'=>'display_name','fields'=>['ID','display_name','user_login']]) as $u){
            if(isset($accounts[(int)$u->ID]))continue;
            echo '<option value="'.esc_attr((string)$u->ID).'"'.selected(self::back_val('mgoms_desktop_user'),(string)$u->ID,false).'>'.esc_html($u->display_name.' ('.$u->user_login.')').'</option>';
        }
        echo '</select></label></div></div></div>';
        // Krok 2: profil
        echo '<div class="mgoms-wiz-step" data-wiz-step="2"><div class="mgoms-wiz-body"><h3>'.esc_html(self::x('What work will this person do?')).'</h3><p class="mgoms-muted">'.esc_html(self::x('The profile decides what the employee sees in the app and what they may change. You can change it later with one click.')).'</p><div class="mgoms-wiz-profs">';
        foreach($profiles as $id=>$pp){
            $desc=['administrator'=>'Everything: sales, amounts, statistics, changes in the store.','kierownik'=>'Warehouse manager: team, packing, taking over.','magazynier'=>'Packing and picking orders, without amounts.','ecommerce'=>'Offers, Allegro, import and prices.'][$id]??sprintf(self::x('Own profile, based on %s.'),self::x(self::PROFILES[$pp['baza']]));
            echo '<label class="mgoms-wiz-prof" style="--prof:'.esc_attr(self::prof_color($id)).'"><input type="radio" name="mgoms_desktop_profil" value="'.esc_attr($id).'"'.checked($prof,$id,false).'><b><span aria-hidden="true">'.esc_html(self::prof_icon($id)).'</span> '.esc_html($pp['nazwa']).'</b><span class="mgoms-muted">'.esc_html($pp['wlasny']?$desc:self::x($desc)).'</span><span class="mgoms-pills">'.self::rights_pills($pp['prawa']).'</span></label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rights_pills(): każdy tekst przez esc_html
        }
        echo '<a class="mgoms-wiz-prof is-new" href="#mgoms-profiles" data-wiz-goto-profiles><b>⧉ '.esc_html(self::x('Create your own profile')).'</b><span class="mgoms-muted">'.esc_html(self::x('copy a ready one and adjust the rights')).'</span></a></div></div></div>';
        // Krok 3: logowanie
        echo '<div class="mgoms-wiz-step" data-wiz-step="3"><div class="mgoms-wiz-body"><h3>'.esc_html(self::x('How will this person log in?')).'</h3><p class="mgoms-muted">'.esc_html(self::x('The app password is separate from the WordPress password.')).'</p>';
        $own=self::back_val('mgoms_desktop_haslo_tryb')==='wlasne';
        echo '<div class="mgoms-wiz-tiles"><label class="mgoms-wiz-tile"><input type="radio" name="mgoms_desktop_haslo_tryb" value="generuj"'.checked(!$own,true,false).'><b>🎲 '.esc_html(self::x('Generate a password')).'</b><span>'.esc_html(self::x('Shown once at the end, to give personally')).'</span></label><label class="mgoms-wiz-tile"><input type="radio" name="mgoms_desktop_haslo_tryb" value="wlasne"'.checked($own,true,false).'><b>⌨️ '.esc_html(self::x('I will type it')).'</b><span>'.esc_html(self::x('At least 8 characters')).'</span></label></div>';
        echo '<div class="mgoms-wiz-fields" data-wiz-pass><label>'.esc_html(self::x('App password')).'<input type="password" name="mgoms_desktop_haslo" autocomplete="new-password" maxlength="128"><small class="mgoms-muted">'.esc_html(self::x('Leave empty to generate a password.')).'</small></label></div>';
        echo '<div class="mgoms-wiz-tiles"><label class="mgoms-wiz-tile is-check"><input type="checkbox" name="mgoms_desktop_karta" value="1"'.checked(self::back_val('mgoms_desktop_karta')==='1',true,false).'><b>🪪 '.esc_html(self::x('Print an employee card')).'</b><span>'.esc_html(self::x('Login with the card and a PIN; the employee sets the PIN after the first login')).'</span></label><label class="mgoms-wiz-tile is-check"><input type="checkbox" name="mgoms_desktop_ukryte" value="1"'.checked(self::back_val('mgoms_desktop_ukryte')==='1',true,false).'><b>🙈 '.esc_html(self::x('Hide on the login list')).'</b><span>'.esc_html(self::x('The name has to be typed')).'</span></label></div></div></div>';
        // Krok 4: komputery
        echo '<div class="mgoms-wiz-step" data-wiz-step="4"><div class="mgoms-wiz-body"><h3>'.esc_html(self::x('On which computers may this person work?')).'</h3><p class="mgoms-muted">'.esc_html(self::x('Usually all. Choose computers when, for example, a warehouse worker should log in only at the packing station.')).'</p>';
        self::computers_fields(self::back_val('mgoms_desktop_kompy_wszystkie')==='0'?(array)self::post('mgoms_desktop_kompy'):null);
        echo '</div></div>';
        echo '<footer class="mgoms-wiz-foot"><button type="button" class="button" data-wiz-back>← '.esc_html(self::x('Back')).'</button><span class="mgoms-muted" data-wiz-count></span><button type="button" class="button button-primary" data-wiz-next>'.esc_html(self::x('Next')).' →</button><button class="button button-primary" data-wiz-submit>✓ '.esc_html(self::x('Create account')).'</button></footer></form></section>';
    }
    /** Skrypt karty kont (dołączony przez WordPress, stały tekst): kreator, wyszukiwarka, przejście do profili. */
    private static function script(){
        if(!wp_script_is('mgoms-center','enqueued'))return;
        $t=wp_json_encode(['step'=>self::x('Step %1$d of %2$d'),'need'=>self::x('Fill in the name and the login name (at least 3 characters).'),'needUser'=>self::x('Choose the WordPress account.')]);
        wp_add_inline_script('mgoms-center','(function(){var T='.$t.';
var w=document.querySelector("[data-mgoms-wiz]");
if(w){var f=w.querySelector("form"),steps=w.querySelectorAll("[data-wiz-step]"),dots=w.querySelectorAll("[data-wiz-dot]"),cur=1,max=steps.length;w.classList.add("is-js");
function rodz(){var r=f.querySelector("input[name=mgoms_desktop_rodzaj]:checked");return r?r.value:"nowe";}
function sync(){w.querySelectorAll("[data-wiz-for]").forEach(function(e){e.hidden=e.getAttribute("data-wiz-for")!==rodz();});var own=f.querySelector("input[name=mgoms_desktop_haslo_tryb]:checked");var p=w.querySelector("[data-wiz-pass]");if(p){p.hidden=!(own&&own.value==="wlasne");if(p.hidden)p.querySelector("input").value="";}}
function show(n){cur=Math.max(1,Math.min(max,n));steps.forEach(function(s){s.hidden=parseInt(s.getAttribute("data-wiz-step"),10)!==cur;});dots.forEach(function(d){var k=parseInt(d.getAttribute("data-wiz-dot"),10);d.className=k<cur?"is-done":(k===cur?"is-cur":"");d.querySelector(".mgoms-wiz-num").textContent=k<cur?"✓":k;});w.querySelector("[data-wiz-back]").style.visibility=cur>1?"visible":"hidden";w.querySelector("[data-wiz-next]").hidden=cur===max;w.querySelector("[data-wiz-submit]").hidden=cur!==max;w.querySelector("[data-wiz-count]").textContent=T.step.replace("%1$d",cur).replace("%2$d",max+1);}
function ok(){var bad=null;steps[cur-1].querySelectorAll("input,select").forEach(function(e){if(!bad&&e.getClientRects().length&&!e.checkValidity())bad=e;});if(bad){bad.reportValidity();return false;}if(cur!==1)return true;if(rodz()==="istniejace"){if(!f.querySelector("select[name=mgoms_desktop_user]").value){alert(T.needUser);return false;}return true;}var n=f.querySelector("[data-wiz-name]"),l=f.querySelector("[data-wiz-login]");if(!n.value.trim()||!/^[A-Za-z0-9._-]{3,60}$/.test(l.value)){alert(T.need);return false;}return true;}
var touched=false,login=f.querySelector("[data-wiz-login]"),name=f.querySelector("[data-wiz-name]");if(login)login.addEventListener("input",function(){touched=true;});
if(name&&login)name.addEventListener("input",function(){if(touched)return;login.value=name.value.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g,"").replace(/ł/g,"l").replace(/[^a-z0-9]+/g,".").replace(/^\.+|\.+$/g,"").slice(0,60);});
f.noValidate=true;f.addEventListener("submit",function(e){for(var k=0;k<steps.length;k++){var bad=null;steps[k].querySelectorAll("input,select").forEach(function(x){if(!bad&&!x.closest("[hidden]:not([data-wiz-step])")&&!x.checkValidity())bad=x;});if(bad){e.preventDefault();show(k+1);bad.reportValidity();return;}}});f.addEventListener("change",sync);sync();f.addEventListener("keydown",function(e){if(e.key==="Enter"&&e.target.tagName==="INPUT"&&cur<max){e.preventDefault();if(ok())show(cur+1);}});
w.querySelector("[data-wiz-next]").addEventListener("click",function(){if(ok())show(cur+1);});
w.querySelector("[data-wiz-back]").addEventListener("click",function(){show(cur-1);});
function open(){var tb=document.querySelector(".mgoms-apps-tabs a[data-pane=mgoms-pane-accounts]");if(tb&&!tb.classList.contains("is-on"))tb.click();var d=document.getElementById("mgoms-wiz-done");if(d)d.hidden=true;w.hidden=false;show(1);w.scrollIntoView({behavior:"smooth",block:"start"});if(name)name.focus();}
document.querySelectorAll("[data-mgoms-add]").forEach(function(b){b.addEventListener("click",open);});
w.querySelector("[data-wiz-close]").addEventListener("click",function(){w.hidden=true;});
var gp=w.querySelector("[data-wiz-goto-profiles]");if(gp)gp.addEventListener("click",function(e){var t=document.querySelector(".mgoms-apps-tabs a[data-pane=mgoms-pane-profiles]");if(t){e.preventDefault();t.click();}});
show(1);w.hidden=!w.getAttribute("data-open");}
var q=document.querySelector("[data-mgoms-emp-search]"),st="all",pf=document.querySelector("[data-mgoms-emp-prof]");function flt(){var t=q?q.value.toLowerCase().trim():"",p=pf?pf.value:"",n=0;document.querySelectorAll("[data-mgoms-emp]").forEach(function(e){var d=e.getAttribute("data-mgoms-emp"),hit=(!t||d.indexOf(t)>-1)&&(st==="all"||d.indexOf("~"+st)>-1)&&(!p||d.indexOf("~p-"+p.toLowerCase())>-1);e.hidden=!hit;if(hit)n++;});var none=document.querySelector(".mgoms-emp-none");if(none)none.hidden=n>0;}if(q)q.addEventListener("input",flt);if(pf)pf.addEventListener("change",flt);function setst(v){st=v;document.querySelectorAll("[data-mgoms-emp-state],[data-mgoms-emp-tile]").forEach(function(b){var k=b.getAttribute("data-mgoms-emp-state")||b.getAttribute("data-mgoms-emp-tile");b.classList.toggle("is-on",k===v);});flt();}document.querySelectorAll("[data-mgoms-emp-state],[data-mgoms-emp-tile]").forEach(function(b){b.addEventListener("click",function(){setst(b.getAttribute("data-mgoms-emp-state")||b.getAttribute("data-mgoms-emp-tile"));});});
})();');
    }
    /** Profile i prawa (zakładka „Profile i prawa”). */
    public static function card_profiles(){
        if(!current_user_can('manage_options'))return;
        $accounts=self::accounts_list();
        $profiles=self::profiles();
        echo '<div class="mgoms-accounts-profiles">';
        // 3a. Profile: lista, kopiuj, zmień nazwę, usuń (1.5.1)
        $counts=[];
        foreach($accounts as $x)$counts[$x['acc']['profil']]=($counts[$x['acc']['profil']]??0)+1;
        echo '<section class="mgoms-tile mgoms-phones-card is-extra" id="mgoms-profiles"><h3>'.esc_html(self::x('Profiles')).'</h3><p class="mgoms-muted">'.esc_html(sprintf(self::x('Copy a profile to make your own: your own name, the rights and default settings of the copied profile, which you then change below. At most %d own profiles.'),self::MAX_OWN_PROFILES)).'</p>';
        echo '<table class="widefat mgoms-accounts-profiles"><thead><tr><th>'.esc_html(self::x('Profile')).'</th><th>'.esc_html(self::x('Based on')).'</th><th>'.esc_html(self::x('Accounts')).'</th><th>'.esc_html(self::x('Change')).'</th></tr></thead><tbody>';
        foreach($profiles as $id=>$pp){
            $n=(int)($counts[$id]??0);
            echo '<tr><td><strong>'.esc_html($pp['nazwa']).'</strong>'.($pp['wlasny']?' <span class="mgoms-pill">'.esc_html(self::x('own')).'</span>':'').'</td><td>'.esc_html(self::x(self::PROFILES[$pp['baza']])).'</td><td>'.esc_html((string)$n).'</td><td>';
            echo '<details class="mgoms-phones-edit"><summary>⧉ '.esc_html(self::x('Copy')).'</summary>';
            self::form_open('profile_copy','mgoms-profiles');
            echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><p><label>'.esc_html(self::x('Name of the new profile')).'<br><input type="text" name="mgoms_desktop_nazwa_profilu" maxlength="40" required class="regular-text" value="'.esc_attr(sprintf(self::x('%s (copy)'),$pp['nazwa'])).'"></label></p><p><button class="button button-primary">'.esc_html(self::x('Create profile')).'</button></p></form></details>';
            if($pp['wlasny']){
                echo '<details class="mgoms-phones-edit"><summary>'.esc_html(self::x('Rename')).'</summary>';
                self::form_open('profile_rename','mgoms-profiles');
                echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><p><input type="text" name="mgoms_desktop_nazwa_profilu" maxlength="40" required class="regular-text" value="'.esc_attr($pp['nazwa']).'"></p><p><button class="button">'.esc_html(self::x('Save')).'</button></p></form></details>';
                echo '<details class="mgoms-phones-revoke"'.(self::$del_preview&&self::$del_preview['profil']===$id?' open':'').'><summary>'.esc_html(self::x('Delete')).'</summary>';
                if(!$n){
                    self::form_open('profile_delete','mgoms-profiles');
                    echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><p>'.esc_html(self::x('No account uses this profile. Deleting cannot be undone.')).'</p><button class="button button-link-delete">'.esc_html(self::x('Yes, delete the profile')).'</button></form>';
                }elseif(self::$del_preview&&self::$del_preview['profil']===$id){
                    $dp=self::$del_preview;
                    echo '<div class="mgoms-accounts-preview" role="status"><p>'.esc_html(sprintf(self::x('These accounts move to the profile %s (their sessions end and they get its default settings):'),self::profile_name($dp['cel']))).'</p><ul>';
                    foreach($dp['konta'] as $x)echo '<li>'.esc_html($x['user']->display_name).'</li>';
                    echo '</ul>';
                    self::form_open('profile_delete','mgoms-profiles');
                    echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><input type="hidden" name="mgoms_desktop_cel" value="'.esc_attr($dp['cel']).'"><input type="hidden" name="mgoms_desktop_token" value="'.esc_attr($dp['token']).'"><p><button class="button button-link-delete">'.esc_html(self::x('Yes, move the accounts and delete the profile')).'</button></p></form></div>';
                }else{
                    self::form_open('profile_delete_preview','mgoms-profiles');
                    echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><p>'.esc_html(sprintf(self::x('Accounts with this profile: %d. Choose where to move them:'),$n)).'</p><p><select name="mgoms_desktop_cel" required>';
                    foreach($profiles as $oid=>$op)if($oid!==$id)echo '<option value="'.esc_attr($oid).'">'.esc_html($op['nazwa']).'</option>';
                    echo '</select></p><p><button class="button">'.esc_html(self::x('Preview')).'</button></p></form>';
                }
                echo '</details>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></section>';

        // 4. Profile: prawa
        echo '<section class="mgoms-tile mgoms-phones-card is-extra"><h3>'.esc_html(self::x('Profiles: rights')).'</h3><p class="mgoms-muted">'.esc_html(self::x('A right works only when the profile has it, the computer is allowed to see it and, for an existing WordPress account, the account has the WordPress rights for it.')).'</p>';
        self::form_open('rights');
        // 1.5.0 (makieta zaakceptowana 28.11.2026): prawa odczytu w niebieskiej belce, prawa zapisu w czerwonej.
        $groups=['read'=>array_diff_key(self::RIGHTS,array_flip(self::WRITE)),'write'=>array_intersect_key(self::RIGHTS,array_flip(self::WRITE))];
        foreach($groups as $g=>$list){
            $w=$g==='write';
            echo '<details class="mgoms-grp'.($w?' is-write':'').'" open><summary><span aria-hidden="true">'.($w?'✎':'👁').'</span> '.esc_html(self::x($w?'Write: what the employee changes in the store':'Read: what the employee sees')).' <span class="mgoms-grp-n">'.esc_html(sprintf(self::x('rights: %d'),count($list))).'</span></summary><div class="mgoms-grp-body">';
            echo '<p class="mgoms-muted">'.esc_html(self::x($w?'Every change is logged. Packing needs the computer permission "Packing", other changes the computer permission "Changes of store data" (tab Computers). The phone only views.':'View only: nothing in the store changes.')).'</p>';
            echo '<table class="widefat mgoms-accounts-rights"><thead><tr><th>'.esc_html(self::x('Right')).'</th>';
            foreach($profiles as $pp)echo '<th>'.esc_html($pp['nazwa']).'</th>';
            echo '</tr></thead><tbody>';
            foreach($list as $r=>$label){
                echo '<tr><td>'.esc_html(self::x($label)).'</td>';
                foreach(array_keys($profiles) as $id)echo '<td><input type="checkbox" name="mgoms_desktop_prawa_'.esc_attr($id).'[]" value="'.esc_attr($r).'" aria-label="'.esc_attr($profiles[$id]['nazwa'].': '.self::x($label)).'"'.checked(in_array($r,$profiles[$id]['prawa'],true),true,false).'></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div></details>';
        }
        echo '<p><button class="button button-primary">'.esc_html(self::x('Save rights')).'</button> <span class="mgoms-muted">'.esc_html(self::x('Changes work from the next request of the app.')).'</span></p></form></section>';

        // 5. Ustawienia domyślne profilu
        echo '<section class="mgoms-tile mgoms-phones-card is-extra"><h3>'.esc_html(self::x('Default settings of the profile')).'</h3><p class="mgoms-muted">'.esc_html(self::x('A new account gets these settings. Every employee changes their own in the app; "Restore profile settings" returns to these.')).'</p><div class="mgoms-accounts-presets">';
        foreach($profiles as $id=>$pp){
            $n=$pp['nazwa'];
            $u=$profiles[$id]['ustawienia'];
            echo '<div class="mgoms-accounts-preset"><h4>'.esc_html(self::x($n)).'</h4>';
            self::form_open('preset');
            echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><p><label>'.esc_html(self::x('Screen after login')).'<br><select name="mgoms_desktop_start">';
            foreach(self::STARTS as $k=>$l)echo '<option value="'.esc_attr($k).'"'.selected($u['start'],$k,false).'>'.esc_html(self::x($l)).'</option>';
            echo '</select></label></p><p><label>'.esc_html(self::x('Text size')).' <select name="mgoms_desktop_tekst">';
            for($t=100;$t<=200;$t+=10)echo '<option value="'.esc_attr((string)$t).'"'.selected((int)$u['tekst'],$t,false).'>'.esc_html($t.' %').'</option>';
            echo '</select></label></p>';
            foreach(['kontrast'=>'High contrast','mniej_animacji'=>'Fewer animations','lektor'=>'Screen reader voice (reads messages aloud)','dzwieki'=>'Sounds'] as $k=>$l)echo '<p><label><input type="checkbox" name="mgoms_desktop_'.esc_attr($k).'" value="1"'.checked(!empty($u[$k]),true,false).'> '.esc_html(self::x($l)).'</label></p>';
            echo '<p><button class="button">'.esc_html(self::x('Save the profile settings')).'</button></p></form>';
            self::form_open('rollout_preview');
            echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><p><button class="button-link">'.esc_html(self::x('Send to the accounts of this profile')).' · '.esc_html(self::x('Preview')).'</button></p></form>';
            if(self::$preview&&self::$preview['profil']===$id){
                $pv=self::$preview;
                echo '<div class="mgoms-accounts-preview" role="status">';
                if(!$pv['konta'])echo '<p>'.esc_html(self::x('No accounts with this profile.')).'</p>';
                else{
                    echo '<p>'.esc_html(sprintf(self::x('These accounts get the default settings of the profile %s (their own settings are replaced, the menu and notifications they set stay):'),self::x($n))).'</p><ul>';
                    foreach($pv['konta'] as $x)echo '<li>'.esc_html($x['user']->display_name).'</li>';
                    echo '</ul><p class="mgoms-muted">'.esc_html(self::x('You can undo it afterwards ("Undo the last sending").')).'</p>';
                    self::form_open('rollout');
                    echo '<input type="hidden" name="mgoms_desktop_profil" value="'.esc_attr($id).'"><input type="hidden" name="mgoms_desktop_token" value="'.esc_attr($pv['token']).'"><p><button class="button button-primary">'.esc_html(self::x('Yes, send')).'</button></p></form>';
                }
                echo '</div>';
            }
            echo '</div>';
        }
        echo '</div>';
        $r=get_option(self::OPT_ROLLOUT,[]);
        if(is_array($r)&&!empty($r['konta'])){
            echo '<p>'.esc_html(sprintf(self::x('Last sending: profile %1$s, %2$s, accounts: %3$d.'),self::profile_name((string)$r['profil']),self::fmt($r['t']??0),count((array)$r['konta']))).' <span class="mgoms-muted">'.esc_html(self::x('Accounts that changed their settings since then are left as they are.')).'</span></p>';
            self::form_open('rollout_undo');
            echo '<p><button class="button">'.esc_html(self::x('Undo the last sending')).'</button></p></form>';
        }
        echo '</section>';

        echo '</div>';
    }
    /** Logowanie, okres dziennika, aktywność i dziennik kont (zakładka „Dziennik i ustawienia”). */
    public static function card_settings(){
        if(!current_user_can('manage_options'))return;
        $set=self::settings();
        echo '<div class="mgoms-accounts-settings" id="mgoms-accounts-settings">';
        // 1. Logowanie
        echo '<section class="mgoms-tile mgoms-phones-card"><h3>'.esc_html(self::x('Login')).'</h3>';
        self::form_open('settings');
        foreach(['lista'=>'List of accounts (tiles with names, then the password)','nazwa'=>'Type the name (nobody sees which accounts exist)'] as $v=>$l)echo '<label class="mgoms-radio"><input type="radio" name="mgoms_desktop_tryb" value="'.esc_attr($v).'"'.checked($set['tryb'],$v,false).'> '.esc_html(self::x($l)).'</label>';
        echo '<p><label>'.esc_html(self::x('Log out after inactivity')).' <select name="mgoms_desktop_bezczynnosc">';
        foreach(self::IDLE as $i)echo '<option value="'.esc_attr((string)$i).'"'.selected($set['bezczynnosc'],$i,false).'>'.esc_html(sprintf(self::x('%d min'),$i)).'</option>';
        echo '</select></label></p><p class="mgoms-option"><label><input type="checkbox" name="mgoms_desktop_wymagaj" value="1"'.checked($set['wymagaj'],true,false).'> <strong>'.esc_html(self::x('Computers require an employee login')).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('On: without a logged-in employee a computer sees nothing but the login screen. Off (default, as before 1.4.0): a computer sees what it is allowed to see, and an employee who logs in sees only what their profile allows.')).'</span></p>';
        echo '<p class="mgoms-option"><label><input type="checkbox" name="mgoms_desktop_jedno" value="1"'.checked($set['jedno'],true,false).'> <strong>'.esc_html(self::x('One login per account')).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('On (default): when an employee logs in on another computer, the app logs them out everywhere else and says where they logged in.')).'</span></p>';
        echo '<p><label>'.esc_html(self::x('Keep the work log for')).' <select name="mgoms_desktop_dziennik_dni">';
        foreach(self::KEEP as $k)echo '<option value="'.esc_attr((string)$k).'"'.selected($set['dziennik_dni'],$k,false).'>'.esc_html(sprintf(self::x('%d days'),$k)).'</option>';
        echo '</select></label><br><span class="mgoms-muted">'.esc_html(self::x('Changes and logins of employees from the apps. Older entries are deleted in the background. Employees are informed in the privacy policy; export and erasure in Tools → Personal data.')).'</span></p>';
        echo '<p class="mgoms-option"><label><input type="checkbox" name="mgoms_desktop_aktywnosc" value="1"'.checked($set['aktywnosc'],true,false).'> <strong>'.esc_html(self::x('Record the activity of employees')).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('Off by default. When on, the apps report every few minutes only whether the employee is active or idle; the administrator sees the time in the app per day and computer. This is monitoring of employees: before turning it on, inform the employees in advance (for example in the work regulations) and keep it only as long as needed. The app shows the employee that the activity is recorded.')).'</span></p>';
        echo '<p><button class="button">'.esc_html(self::x('Save login settings')).'</button></p></form>';
        if(self::activity_rows()){
            // 1.5.2 (właściciel 28.11.2026): usunięcie zebranych danych aktywności z podglądem (ile wpisów, których kont) i potwierdzeniem.
            echo '<details class="mgoms-phones-revoke"'.(self::$purge_preview?' open':'').'><summary>'.esc_html(self::x('Delete the collected activity data')).'</summary>';
            if(self::$purge_preview){
                $pp=self::$purge_preview;
                echo '<div class="mgoms-accounts-preview" role="status"><p>'.esc_html(sprintf(self::x('Entries to delete: %d (one entry = one employee, computer and day). Accounts:'),$pp['wiersze'])).'</p><ul>';
                foreach($pp['konta'] as $n)echo '<li>'.esc_html($n).'</li>';
                echo '</ul><p>'.esc_html(self::x('This cannot be undone. Logins and the work log stay.')).'</p>';
                self::form_open('activity_purge');
                echo '<input type="hidden" name="mgoms_desktop_token" value="'.esc_attr($pp['token']).'"><p><button class="button button-link-delete">'.esc_html(self::x('Yes, delete the activity data')).'</button></p></form></div>';
            }else{
                self::form_open('activity_purge_preview');
                echo '<p><button class="button">'.esc_html(self::x('Preview')).'</button></p></form>';
            }
            echo '</details>';
        }
        echo '</section>';

        // Dziennik kont i logowań
        $log=array_slice(self::log_all(),0,300);
        if($log){
            $labels=['added'=>'account added','changed'=>'account changed','password'=>'app password changed','removed'=>'removed from the app','login'=>'logged in','failed'=>'wrong password','blocked'=>'blocked for 15 minutes after 5 wrong passwords','blocked_all'=>'blocked on all computers for 15 minutes after 15 wrong attempts','pin_locked'=>'card PIN switched off after 10 wrong PINs in a row','logout'=>'logged out','settings'=>'login settings changed','rights'=>'profile rights changed','preset'=>'default settings of the profile changed','rollout'=>'default settings sent to the accounts','undo'=>'sending undone','deleted'=>'the WordPress user was deleted','elsewhere'=>'logged out on other computers after a login on this one','card'=>'new employee card printed','card_revoke'=>'employee card revoked','pin'=>'PIN for the card set in the app','check'=>'account check: tutorial','task'=>'change from the app (module task)','task_undo'=>'change from the app undone','profile_add'=>'own profile created','profile_rename'=>'own profile renamed','profile_delete'=>'own profile deleted','pakowanie'=>'packed','przejecie'=>'took over packing','activity_purge'=>'collected activity data deleted'];
            echo '<details class="mgoms-phones-log" id="mgoms-accounts-log"><summary>'.esc_html(self::x('Log of accounts and logins')).'</summary><ul>';
            foreach($log as $e){
                if(!is_array($e))continue;
                $who=(int)($e['u']??0);
                $wu=$who?get_userdata($who):null;
                $author=$who===0?self::x(in_array($e['a']??'',['login','failed','blocked','blocked_all','pin_locked','logout'],true)?'app':'system'):($wu?$wu->display_name:sprintf(self::x('user no. %d (deleted)'),$who));
                $k=(int)($e['k']??0);
                $ku=$k?get_userdata($k):null;
                $acc=$k?($ku?$ku->display_name:sprintf(self::x('user no. %d (deleted)'),$k)):'';
                echo '<li>'.esc_html(self::fmt($e['t']??0)).($acc!==''?' · <strong>'.esc_html($acc).'</strong>':'').': '.esc_html(self::x($labels[$e['a']??'']??'account changed')).' · '.esc_html($author).(!empty($e['i'])?' <span class="mgoms-muted">('.esc_html((string)$e['i']).')</span>':'').'</li>';
            }
            echo '</ul></details>';
        }
        echo '</div>';
    }
    /** 1.5.0: czy karta ma się otworzyć na zakładce kont (komunikat, hasło, karta albo podgląd z tego żądania). */
    public static function wants_focus(){ return self::$notice!==''||self::$password!==null||self::$card!==null||self::$preview!==null||self::$del_preview!==null||self::$purge_preview!==null||isset($_GET['mgoms_desktop']); } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko wybór zakładki
}
