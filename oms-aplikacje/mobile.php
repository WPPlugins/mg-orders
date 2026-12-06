<?php
if(!defined('ABSPATH'))exit;

/**
 * MG OMS Center 1.2.0: strona sklepu dla aplikacji MG OMS Mobile (Android, tylko podgląd).
 *
 * Umowa: `mobile-api.json` (schemat odpowiedzi) i `mg-oms-mobile/umowa/README.md`. Zasady (fundament):
 * - Telefon łączy się wyłącznie ze sklepem; nic nie idzie przez mgoms.pl ani inny serwer (zasada 4). Kod QR liczony tutaj (mobile-qr.php).
 * - Punkt REST `mgoms-mobile/v1` istnieje tylko wtedy, gdy w sklepie jest telefon; same trasy GET, bez zapisu danych sklepu.
 *   Trasy rejestrują się tylko dla żądań tej przestrzeni; bez ważnego klucza każda odpowiedź to 401; odpowiedzi nigdy nie trafiają
 *   do pamięci podręcznej (wtyczki cache, serwer, CDN), bo pamięć podręczna nie zna nagłówka z kluczem.
 * - Klucz telefonu `mgm1_<id>_<sekret>` tylko w nagłówku X-MGOMS-Key; w bazie skrót sekretu. Klucz nie loguje do WordPressa
 *   (bez `determine_current_user`), więc nie działa w /wp/v2, panelu ani WooCommerce REST. Ciasteczka są tu bez znaczenia.
 * - Zakres pilnuje sklep: trasa spoza zakresu = 403 `poza_zakresem`; bez prawa do kwot każda kwota = null, a z danych modułów
 *   idzie tylko to, co moduł oznaczył `'kwota' => false` (domyślnie zakaz); dane kupujących tylko przy zgodzie i tylko {nazwa, miasto};
 *   tekst zdarzeń zawsze bez danych osobowych i kwot; moduły spoza listy telefonu nie trafiają do odpowiedzi (wyjątek od 1.3.1: etykieta kanału zamówienia {id, nazwa, kolor}, bez konta); telefon nie widzi
 *   więcej niż konto, które go dodało (uprawnienia WooCommerce i uprawnienie modułu `capability`).
 * - Błędy mają jeden kształt `{ "api": 1, "kod": … }`: 401 `klucz` (klucz zły, odebrany albo wygasły: aplikacja usuwa sklep),
 *   403 `wylaczony` (telefon chwilowo wyłączony, wróci sam: aplikacja zostawia sklep), 429 `limit`, 403 `poza_zakresem`, 404 `nie_ma`,
 *   400 `zle_parametry`, 500 `blad`. Telefon może wysłać najwyżej 120 zapytań na minutę (szukanie i skaner: 30).
 *
 * Moduł dokłada dane opcjonalnym kluczem `mobile` we wpisie `mgoms_center_modules` (bez niego działa jak dotąd, kafelkiem):
 *   'mobile' => [
 *     'karta'       => callable(): ['sekcje' => [['tytul' => ..., 'wiersze' => [[tekst, wartość, warn?, link?, 'kwota' => false, 'osobowe' => bool], ...]], ...]]
 *     'rodzaje'     => ['allegro.zwrot' => 'Nowy zwrot', ...]  albo  [['id' => ..., 'nazwa' => ..., 'domyslnie' => bool], ...]
 *     'zdarzenia'   => callable(int $od): [['id', 'rodzaj', 'czas' (znacznik czasu albo ISO), 'tekst', 'cel'?, 'kwota'? (liczba w walucie sklepu albo false), 'dane_osobowe'?], ...]
 *     'stan'        => callable(): [[id, 'blad'|'uwaga', tekst, od (ISO albo znacznik), link?, 'kwota' => false, 'osobowe' => bool], ...]
 *     'produkt'     => callable(int $product_id): [Sekcja, ...]
 *     'zamowienie'  => callable(int $order_id): [Sekcja, ...]                     (1.6.5: sekcje modułu w szczegółach zamówienia)
 *     'lokalizacje' => callable(int[] $product_ids): [product_id => 'A-03-2', ...]   (MG Magazyn)
 *     'kompletacja' => callable(): [order_id, ...]                                   (MG Zamówienia)
 *     'kompletacja_razem' => callable(): int                                        (1.6.6: liczba wszystkich do kompletacji)
 *     'statusy'     => callable(): ['grupy' => [['id', 'nazwa'], …], 'statusy' => [slug => ['kolor' => '#rrggbb', 'grupa' => id], …]] (MG Zamówienia, 1.3.1)
 *     'dziennik'    => callable(): [['wersja' => ..., 'data' => 'RRRR-MM-DD', 'zmiany' => [tekst, ...]], ...] (od najnowszej)
 *   ]
 * Zasady dla modułu (łącznik je egzekwuje):
 * - `'kwota' => false` znaczy „ten element nie zawiera kwot”. Telefon bez prawa do kwot dostaje: wartość faktu albo wiersza tylko
 *   z elementu tak oznaczonego (inaczej null), opis kafelka tylko gdy cały kafelek (tablica z `tile`) ma `'kwota' => false`
 *   (inaczej pusty opis), pełny tekst problemu `stan` i zdarzenia tylko gdy są tak oznaczone (inaczej nazwa rodzaju). Kwoty
 *   podajemy wyłącznie w polach wartości i w polu `kwota` zdarzenia, nigdy w etykietach, tytułach i nazwach rodzajów.
 * - Dane osobowe: wiersz `'osobowe' => true` bez zgody telefonu wychodzi jako „Kupujący ukryty” bez wartości i bez linku; problem
 *   `'osobowe' => true` bez zgody jako nazwa rodzaju; zdarzenie `'dane_osobowe' => true` zawsze jako nazwa rodzaju. Kafelek, tytuły
 *   sekcji i nazwy rodzajów nigdy nie zawierają danych osobowych. Adresy e-mail łącznik zakrywa w każdym tekście modułu.
 * - Id rodzaju i problemu zaczyna się od id modułu (`allegro.zwrot`); `woo.*` i `center.*` należą do łącznika. Problem `stan` staje się
 *   powiadomieniem, gdy jego id jest w `rodzaje` i ma stały czas `od`. `czas` zdarzenia też musi być stały.
 * - Linki tylko do panelu tego sklepu (pełny adres http/https); inne łącznik pomija.
 * - Każda funkcja modułu tylko czyta, ma limit (10 sekcji po 20 wierszy, 200 zdarzeń, 20 problemów) i jest wywoływana z ochroną:
 *   błąd modułu nie psuje odpowiedzi, a po 5 sekundach kolejne moduły są pomijane. Wyniki `karta` i `stan` są pamiętane 60 s.
 */
final class MGOMS_Orders_Api_Mobile {
    /** 2.0: wersja umowy API (semver). Zamrożone w v1: przestrzeń, QR v=1, format klucza, znaczenie 404 z i bez pola kod, obecne 401/403, `api` = 1. */
    const CONTRACT='2.0.0';
    const API=1;
    const NS='mgoms-mobile/v1';
    const OPT_DEVICES='mgoms_center_mobile_devices';
    const OPT_LOG='mgoms_center_mobile_log';
    const OPT_EVENTS='mgoms_center_mobile_events';
    /** Pierwsze użycie, „ostatnio widziany” i wersja aplikacji osobno: zapis z API nigdy nie przywróci telefonu, któremu odebrano dostęp. */
    const OPT_SEEN='mgoms_center_mobile_seen';
    /** 1.2.2: „1” = kierownicy sklepu mogą odbierać dostęp telefonom pracowników (dodanym przez osoby bez manage_options); zmienia tylko administrator. Domyślnie brak = nie. */
    const OPT_STAFF_REVOKE='mgoms_center_mobile_staff_revoke';
    const PLAY_URL='https://play.google.com/store/apps/details?id=pl.mgoms.mobile';
    /** 1.3.5: strona aplikacji MG OMS Desktop (na razie „wkrótce”; bez odnośnika do repozytorium wydań i bez kodu do Flatpaka). */
    const DESKTOP_URL='https://mgoms.pl/mg-oms-desktop/';
    /**
     * 1.3.5 (plan MG OMS Desktop, pytanie 5): komputer to urządzenie w tym samym mechanizmie kluczy, z polem 'rodzaj'=>'komputer'.
     * Urządzenie bez pola (telefony sprzed 1.3.5) to telefon. Limit, dziennik i odbieranie dostępu są wspólne.
     * To tylko pierwszy krok: pełna zakładka (konta pracowników, profile, zapis) przyjdzie z etapem 1 MG OMS Desktop 1.0.
     * Teksty panelu dla komputera: angielski tekst telefonu => angielski tekst komputera (tłumaczenia w TR).
     */
    const PC=[
        'Your phones'=>'Your computers','No phones yet.'=>'No computers yet.','Without phones the store has no access point for the app.'=>'Add a computer to connect the MG OMS Desktop app.',
        'Phone'=>'Computer','Add phone'=>'Add computer','Name it, choose what it sees and scan the QR code in the app.'=>'Name it, choose what it sees and enter the key in the app.',
        'Phone name'=>'Computer name','e.g. Marcin\'s Samsung'=>'e.g. Office laptop','Create QR code'=>'Create key','What the phone sees'=>'What the computer sees',
        'Show buyer data to this phone'=>'Show buyer data to this computer','Enter the phone name.'=>'Enter the computer name.','Choose what the phone sees.'=>'Choose what the computer sees.',
        'Phone settings saved.'=>'Computer settings saved.','This phone no longer exists.'=>'This computer no longer exists.',
        'Too many phones. Revoke access for unused phones first.'=>'Too many devices (phones and computers). Revoke access for unused ones first.',
        'The app on that phone removes this store the next time it connects. If the phone does not connect within 30 days, remove the store in the app by hand.'=>'The app on that computer removes this store the next time it connects. If the computer does not connect within 30 days, remove the store in the app by hand.',
        'The phone stops working immediately and this cannot be undone. To connect it again, create a new QR code.'=>'The computer stops working immediately and this cannot be undone. To connect it again, create a new key.',
        'Only the person who added this phone or an administrator can revoke its access.'=>'Only the person who added this computer or an administrator can revoke its access.',
        'Only the person who added this phone or an administrator can change what it sees.'=>'Only the person who added this computer or an administrator can change what it sees.',
        'Only the person who added this phone or an administrator can change what it sees or revoke its access.'=>'Only the person who added this computer or an administrator can change what it sees or revoke its access.',
        'Waiting for the scan until %s'=>'Waiting for the app until %s','Close the code'=>'Close the key','The code has expired. Create a new one.'=>'The key has expired. Create a new one.',
        'Unused phones expire after 90 days. A phone also stops working when the person who added it loses shop manager rights.'=>'Unused computers expire after 90 days. A computer also stops working when the person who added it loses shop manager rights.',
        'Phone log'=>'Log of phones and computers',
    ];
    /** Nieużyty kod QR wygasa po 15 minutach, nieużywany telefon po 90 dniach. */
    const PENDING=900;
    const IDLE=7776000;
    /** Stany, z których telefon wraca sam (uprawnienia, pulpit tylko dla administratorów, konto chwilowo nieczytelne): 403 `wylaczony`. */
    const REVERSIBLE=['nocap','noadmin','nouser'];
    /** Ogólny limit zapytań jednego telefonu na minutę (szukanie i skaner mają własny, 30). */
    const RATE=120;
    const MAX_DEVICES=50;
    const SCOPES=['kwoty','statystyki','zamowienia','produkty','kompletacja','stan'];
    /** Nazwy przełączników zakresu poza kwotami (panel, dziennik). */
    const SCOPE_NAMES=['statystyki'=>'Sales statistics and charts','zamowienia'=>'Orders','produkty'=>'Products and scanner','kompletacja'=>'Pick list','stan'=>'Store status (WP-Cron, task queue, module problems)'];
    /** Stany zamówień liczone jako sprzedaż („Dziś”, statystyki); filtr mgoms_center_mobile_sales_statuses. */
    const SALES=['processing','completed','on-hold'];
    const LOCALES=['pl'=>'pl_PL','en'=>'en_US','de'=>'de_DE'];
    /** Teksty: źródło angielskie => [polski, niemiecki]. */
    const TR=[
        // 2.0
        'Security fixes for the apps come with MG Orders updates.'=>['Poprawki bezpieczeństwa aplikacji przychodzą z aktualizacjami MG Zamówień.','Sicherheitskorrekturen der Apps kommen mit den Updates von MG Orders.'],
        'Turn on automatic updates for this plugin so they arrive without you having to remember.'=>['Włącz automatyczne aktualizacje tej wtyczki, żeby przychodziły bez pamiętania o nich.','Aktivieren Sie automatische Updates für dieses Plugin, damit sie ohne Ihr Zutun ankommen.'],
        'Turn on automatic updates'=>['Włącz automatyczne aktualizacje','Automatische Updates aktivieren'],
        'No, thanks'=>['Nie, dziękuję','Nein, danke'],
        // 1.7.0
        'People'=>['Ludzie','Personen'],
        'Devices'=>['Urządzenia','Geräte'],
        'Other'=>['Inne','Sonstiges'],
        'A profile says what the employee sees and what they may change in the store. The computer can only narrow it.'=>['Profil mówi, co pracownik widzi i co może zmieniać w sklepie. Komputer może to tylko zawęzić.','Ein Profil legt fest, was die Person sieht und im Shop ändern darf. Der Computer kann es nur einschränken.'],
        'Computers with the MG OMS Desktop app: what they show and whether they may pack or change store data.'=>['Komputery z aplikacją MG OMS Desktop: co pokazują i czy mogą pakować albo zmieniać dane sklepu.','Computer mit der App MG OMS Desktop: was sie zeigen und ob sie packen oder Shopdaten ändern dürfen.'],
        'Phones with the MG OMS Mobile app: a read-only view of the store.'=>['Telefony z aplikacją MG OMS Mobile: podgląd sklepu tylko do odczytu.','Telefone mit der App MG OMS Mobile: Ansicht des Shops nur zum Lesen.'],
        'Who added, changed or revoked what, and the login settings of the apps.'=>['Kto co dodał, zmienił albo odebrał, i ustawienia logowania aplikacji.','Wer was hinzugefügt, geändert oder entzogen hat, und die Anmeldeeinstellungen der Apps.'],
        // 1.6.7: „Dane do wysyłki”
        'Shipping data for packing on this computer: delivery address, phone, buyer note and order notes'=>['Dane do wysyłki przy pakowaniu na tym komputerze: adres dostawy, telefon, uwaga kupującego i notatki zamówienia','Versanddaten zum Verpacken an diesem Computer: Lieferadresse, Telefon, Käuferhinweis und Bestellnotizen'],
        'The packer sees where and to whom the parcel goes. Selected by itself when you allow packing on a new computer; you can clear it. Off for existing computers until you select it. Only for computers, never for phones (GDPR: only for people who send parcels).'=>['Pakujący widzi, dokąd i do kogo idzie paczka. Zaznacza się samo, gdy pozwolisz na pakowanie na nowym komputerze; możesz to odznaczyć. Dla istniejących komputerów wyłączone, dopóki sam nie zaznaczysz. Tylko komputery, nigdy telefony (RODO: tylko dla osób, które wysyłają paczki).','Die packende Person sieht, wohin und an wen das Paket geht. Wird automatisch ausgewählt, wenn Sie das Verpacken an einem neuen Computer erlauben; Sie können es abwählen. Für bestehende Computer aus, bis Sie es auswählen. Nur Computer, nie Telefone (DSGVO: nur für Personen, die Pakete versenden).'],
        'shipping data visible'=>['dane do wysyłki widoczne','Versanddaten sichtbar'],'shipping data hidden'=>['dane do wysyłki ukryte','Versanddaten verborgen'],'Shipping data'=>['Dane do wysyłki','Versanddaten'],
        // 1.6.5: ramka Allegro w szczegółach zamówienia
        'yes'=>['tak','ja'],'no'=>['nie','nein'],'Buyer on Allegro'=>['Kupujący na Allegro','Käufer auf Allegro'],'Delivery'=>['Dostawa','Lieferung'],
        'Cash on delivery'=>['Pobranie','Nachnahme'],'Ship by'=>['Wyślij do','Versand bis'],'Packages expected by Allegro'=>['Paczki oczekiwane przez Allegro','Von Allegro erwartete Pakete'],'Pickup point'=>['Punkt odbioru','Abholstelle'],
        // 1.6.0: strona „Pracownicy i aplikacje”, kreator, samouczek
        'Employees'=>['Pracownicy','Mitarbeiter'],
        'Profiles and rights'=>['Profile i prawa','Profile und Rechte'],
        'First time here?'=>['Pierwszy raz tutaj?','Zum ersten Mal hier?'],
        'The tutorial shows in 7 steps where to add employees, computers and phones. It changes nothing.'=>['Samouczek pokaże w 7 krokach, gdzie dodać pracowników, komputery i telefony. Niczego nie zmienia.','Die Anleitung zeigt in 7 Schritten, wo Sie Mitarbeiter, Computer und Telefone hinzufügen. Sie ändert nichts.'],
        'Start the tutorial'=>['Uruchom samouczek','Anleitung starten'],
        'Tutorial · step %1$d of %2$d'=>['Samouczek · krok %1$d z %2$d','Anleitung · Schritt %1$d von %2$d'],
        'Back'=>['Wstecz','Zurück'],
        'Next'=>['Dalej','Weiter'],
        'Finish'=>['Zakończ','Beenden'],
        'Skip the tutorial'=>['Pomiń samouczek','Anleitung überspringen'],
        'Tabs and colors'=>['Zakładki i kolory','Tabs und Farben'],
        'Everything about the apps is here, in five tabs. Blue means reading (what the employee sees), red means writing (what the employee changes in the store).'=>['Wszystko o aplikacjach jest tutaj, w pięciu zakładkach. Niebieski to odczyt (co pracownik widzi), czerwony to zapis (co pracownik zmienia w sklepie).','Alles zu den Apps finden Sie hier in fünf Tabs. Blau bedeutet Lesen (was die Person sieht), Rot bedeutet Schreiben (was die Person im Shop ändert).'],
        'Add an employee'=>['Dodaj pracownika','Mitarbeiter hinzufügen'],
        'The wizard takes 5 short steps: who it is, profile, login, computers. At the end you get the password and a card to print.'=>['Kreator ma 5 krótkich kroków: kto to, profil, logowanie, komputery. Na końcu dostajesz hasło i kartę do druku.','Der Assistent hat 5 kurze Schritte: wer, Profil, Anmeldung, Computer. Am Ende erhalten Sie das Passwort und eine Karte zum Drucken.'],
        'A profile decides what the employee sees and changes. Copy a ready profile to make your own with different rights.'=>['Profil decyduje, co pracownik widzi i zmienia. Skopiuj gotowy profil, żeby zrobić własny z innymi prawami.','Ein Profil bestimmt, was die Person sieht und ändert. Kopieren Sie ein fertiges Profil, um ein eigenes mit anderen Rechten zu erstellen.'],
        'Connect a computer'=>['Połącz komputer','Computer verbinden'],
        'Add a computer and enter the one-time key in the MG OMS Desktop app. The key works for a short time and only once.'=>['Dodaj komputer i wpisz jednorazowy klucz w aplikacji MG OMS Desktop. Klucz działa krótko i tylko raz.','Fügen Sie einen Computer hinzu und geben Sie den Einmalschlüssel in der App MG OMS Desktop ein. Der Schlüssel gilt kurz und nur einmal.'],
        'Rights of a computer'=>['Uprawnienia komputera','Rechte eines Computers'],
        'Every computer has its own rights: blue bars are reading, red ones writing. An employee never gets more than the computer allows.'=>['Każdy komputer ma własne uprawnienia: niebieskie belki to odczyt, czerwone to zapis. Pracownik nigdy nie dostanie więcej, niż pozwala komputer.','Jeder Computer hat eigene Rechte: Blaue Leisten sind Lesen, rote Schreiben. Eine Person bekommt nie mehr, als der Computer erlaubt.'],
        'MG OMS Mobile only reads: sales, orders and stock on the phone. Connect it with a QR code.'=>['MG OMS Mobile tylko czyta: sprzedaż, zamówienia i stany na telefonie. Połączysz go kodem QR.','MG OMS Mobile liest nur: Verkäufe, Bestellungen und Bestände auf dem Telefon. Verbinden Sie es per QR-Code.'],
        'Login rules, the work log and the activity of employees (off by default). Every change is recorded here.'=>['Zasady logowania, dziennik pracy i aktywność pracowników (domyślnie wyłączona). Każda zmiana jest tu zapisana.','Anmelderegeln, Arbeitsprotokoll und Aktivität der Mitarbeiter (standardmäßig aus). Jede Änderung wird hier protokolliert.'],
        'packing allowed'=>['pakowanie dozwolone','Verpacken erlaubt'],
        'Phones'=>['Telefony','Telefone'],'Computers'=>['Komputery','Computer'],'Accounts and profiles'=>['Konta i profile','Konten und Profile'],'Log and settings'=>['Dziennik i ustawienia','Protokoll und Einstellungen'],
        'Read: what the employee sees'=>['Odczyt: co pracownik widzi','Lesen: was die Person sieht'],'Write: what the employee changes in the store'=>['Zapis: co pracownik zmienia w sklepie','Schreiben: was die Person im Shop ändert'],
        'Read'=>['Odczyt','Lesen'],'Write: what may be changed from this computer'=>['Zapis: co wolno zmieniać z tego komputera','Schreiben: was an diesem Computer geändert werden darf'],'on: %d'=>['włączone: %d','aktiv: %d'],
        'Workstation and login'=>['Stanowisko i logowanie','Arbeitsplatz und Anmeldung'],'The phone app only views the store: it changes nothing, so there are no write rights here.'=>['Aplikacja na telefon tylko podgląda sklep i niczego nie zmienia, dlatego nie ma tu uprawnień do zapisu.','Die Handy-App zeigt den Shop nur an und ändert nichts, daher gibt es hier keine Schreibrechte.'],
        'Full view'=>['Pełny podgląd','Vollansicht'],'Orders'=>['Zamówienia','Bestellungen'],'Products'=>['Produkty','Produkte'],'Pick list'=>['Kompletacja','Kommissionierung'],'Statistics'=>['Statystyki','Statistik'],'Store status'=>['Stan sklepu','Shopstatus'],'Amounts'=>['Kwoty','Beträge'],'Nothing'=>['Nic','Nichts'],'Buyer data'=>['Dane kupujących','Käuferdaten'],
        'Packing'=>['Pakowanie','Verpacken'],'Changes'=>['Zmiany','Änderungen'],'no changes'=>['bez zapisu','ohne Schreiben'],
        'workstation mode'=>['tryb stanowiska','Arbeitsplatzmodus'],
        'changes allowed'=>['zmiany dozwolone','Änderungen erlaubt'],
        'Changes of store data from this computer'=>['Zmiany danych sklepu z tego komputera','Änderungen von Shopdaten an diesem Computer'],
        'Off by default. A logged-in employee changes only what the profile allows (orders, products, prices, offers, content) through the tasks of MG modules: always after a preview, logged and, where the module allows, with undo.'=>['Domyślnie wyłączone. Zalogowany pracownik zmienia tylko to, na co pozwala jego profil (zamówienia, produkty, ceny, oferty, treści), przez zadania modułów MG: zawsze po podglądzie, z wpisem w dzienniku i, gdzie moduł na to pozwala, z cofnięciem.','Standardmäßig aus. Eine angemeldete Person ändert nur, was ihr Profil erlaubt (Bestellungen, Produkte, Preise, Angebote, Inhalte), über die Aufgaben der MG-Module: immer nach einer Vorschau, protokolliert und, wo das Modul es erlaubt, mit Rückgängig.'],
        'Pinned to the workstation mode'=>['Przypięty do trybu stanowiska','An den Arbeitsplatzmodus gebunden'],
        'The app on this computer opens full screen for the warehouse; leaving it needs a login of an Administrator or a Manager. Off by default.'=>['Aplikacja na tym komputerze otwiera się na pełnym ekranie dla magazynu; wyjście wymaga zalogowania Administratora albo Kierownika. Domyślnie wyłączone.','Die App auf diesem Computer öffnet sich im Vollbild für das Lager; zum Verlassen ist die Anmeldung einer Administration oder Leitung nötig. Standardmäßig aus.'],
        'Packing from this computer (start, stop and finish packing; the first change of store data from the app)'=>['Pakowanie z tego komputera (zacznij, przerwij i zakończ pakowanie; pierwsza zmiana danych sklepu z aplikacji)','Verpacken an diesem Computer (Verpacken beginnen, abbrechen und abschließen; die erste Änderung von Shopdaten aus der App)'],
        'Off by default. Works only for a logged-in employee whose profile has the right "Packing" and only with MG Orders.'=>['Domyślnie wyłączone. Działa tylko dla zalogowanego pracownika z prawem „Pakowanie” w profilu i tylko z MG Zamówienia.','Standardmäßig aus. Wirkt nur für eine angemeldete Person mit dem Recht „Verpacken“ im Profil und nur mit MG Orders.'],
        'Phones (MG OMS Mobile)'=>['Telefony (MG OMS Mobile)','Telefone (MG OMS Mobile)'],
        'The MG OMS Mobile app shows this store dashboard on an Android phone. View only: nothing in the store can be changed from the phone. The phone connects only to your store, never through mgoms.pl.'=>['Aplikacja MG OMS Mobile pokazuje pulpit tego sklepu na telefonie z Androidem. Tylko podgląd: z telefonu nic w sklepie nie zmienisz. Telefon łączy się wyłącznie z Twoim sklepem, nigdy przez mgoms.pl.','Die App MG OMS Mobile zeigt das Dashboard dieses Shops auf einem Android-Telefon. Nur Ansicht: Vom Telefon aus lässt sich im Shop nichts ändern. Das Telefon verbindet sich nur mit Ihrem Shop, nie über mgoms.pl.'],
        'Get the app on Google Play'=>['Pobierz aplikację z Google Play','App bei Google Play herunterladen'],
        'Scan to open Google Play'=>['Zeskanuj, żeby otworzyć Google Play','Scannen, um Google Play zu öffnen'],
        'Only shop managers (manage_woocommerce) can add phones.'=>['Telefony dodaje tylko kierownik sklepu (uprawnienie manage_woocommerce).','Telefone können nur Shop-Manager hinzufügen (Berechtigung manage_woocommerce).'],
        'This store does not use HTTPS, so the app will not connect. Enable HTTPS (SSL) for the store first.'=>['Sklep nie używa HTTPS, więc aplikacja się nie połączy. Najpierw włącz HTTPS (SSL) dla sklepu.','Dieser Shop verwendet kein HTTPS, daher kann sich die App nicht verbinden. Aktivieren Sie zuerst HTTPS (SSL) für den Shop.'],
        'No phones yet. When you add the first phone, the store opens a read-only access point for the app; without phones it does not exist.'=>['Nie ma jeszcze telefonów. Po dodaniu pierwszego telefonu sklep otwiera punkt dostępu tylko do odczytu dla aplikacji; bez telefonów go nie ma.','Noch keine Telefone. Wenn Sie das erste Telefon hinzufügen, öffnet der Shop einen schreibgeschützten Zugangspunkt für die App; ohne Telefone gibt es ihn nicht.'],
        'Add phone'=>['Dodaj telefon','Telefon hinzufügen'],
        'Phone name'=>['Nazwa telefonu','Name des Telefons'],
        'e.g. Marcin\'s Samsung'=>['np. Samsung Marcina','z. B. Samsung von Marcin'],
        'What the phone sees'=>['Co widzi telefon','Was das Telefon sieht'],
        'Full view'=>['Pełny podgląd','Vollansicht'],
        'Everything the person adding the phone sees on the dashboard, without buyer data.'=>['Wszystko, co na pulpicie widzi osoba dodająca telefon, bez danych kupujących.','Alles, was die Person, die das Telefon hinzufügt, im Dashboard sieht, ohne Käuferdaten.'],
        'Warehouse: no amounts'=>['Magazyn: bez kwot','Lager: ohne Beträge'],
        'Orders without amounts, products without prices, pick list and stock status; only MG Magazyn and MG Orders.'=>['Zamówienia bez kwot, produkty bez cen, kompletacja i stan sklepu; tylko MG Magazyn i MG Zamówienia.','Bestellungen ohne Beträge, Produkte ohne Preise, Kommissionierliste und Shop-Status; nur MG Magazyn und MG Orders.'],
        'Custom'=>['Własny','Benutzerdefiniert'],
        'Amounts (sales, prices, order values)'=>['Kwoty (sprzedaż, ceny, wartości zamówień)','Beträge (Umsatz, Preise, Bestellwerte)'],
        'Sales statistics and charts'=>['Statystyki sprzedaży i wykresy','Verkaufsstatistiken und Diagramme'],
        'Orders'=>['Zamówienia','Bestellungen'],
        'Products and scanner'=>['Produkty i skaner','Produkte und Scanner'],
        'Pick list'=>['Kompletacja','Kommissionierliste'],
        'Store status (WP-Cron, task queue, module problems)'=>['Stan sklepu (WP-Cron, kolejka zadań, problemy modułów)','Shop-Status (WP-Cron, Aufgabenwarteschlange, Modulprobleme)'],
        'Show buyer data to this phone'=>['Pokazuj temu telefonowi dane kupujących','Diesem Telefon Käuferdaten zeigen'],
        'Only the buyer\'s name and city, never e-mail, phone or address. Turn it on only for a phone of a person who handles orders (GDPR: minimum data). Notifications never contain buyer data.'=>['Tylko imię i nazwisko kupującego oraz miasto, nigdy e-mail, telefon ani adres. Włącz tylko dla telefonu osoby, która obsługuje zamówienia (RODO: minimum danych). Powiadomienia nigdy nie zawierają danych kupujących.','Nur Name und Ort des Käufers, nie E-Mail, Telefon oder Adresse. Nur für das Telefon einer Person einschalten, die Bestellungen bearbeitet (DSGVO: Datenminimierung). Benachrichtigungen enthalten nie Käuferdaten.'],
        'Modules'=>['Moduły','Module'],
        'All modules, also those added later'=>['Wszystkie moduły, także dodane później','Alle Module, auch später hinzugefügte'],
        'Only the selected modules'=>['Tylko zaznaczone moduły','Nur die ausgewählten Module'],
        'A module added later stays hidden until you select it here.'=>['Moduł dodany później będzie ukryty, dopóki go tu nie zaznaczysz.','Ein später hinzugefügtes Modul bleibt verborgen, bis Sie es hier auswählen.'],
        'Create QR code'=>['Utwórz kod QR','QR-Code erstellen'],
        'Scan this code in the MG OMS Mobile app'=>['Zeskanuj ten kod w aplikacji MG OMS Mobile','Scannen Sie diesen Code in der App MG OMS Mobile'],
        'The code is shown only once and contains the phone key. Do not photograph it or send it to anyone. If nobody scans it, it expires in:'=>['Kod pokazujemy tylko raz i zawiera klucz telefonu. Nie fotografuj go i nikomu nie wysyłaj. Jeśli nikt go nie zeskanuje, wygaśnie za:','Der Code wird nur einmal angezeigt und enthält den Schlüssel des Telefons. Fotografieren Sie ihn nicht und senden Sie ihn an niemanden. Wenn ihn niemand scannt, läuft er ab in:'],
        'The code has expired. Create a new one.'=>['Kod wygasł. Utwórz nowy.','Der Code ist abgelaufen. Erstellen Sie einen neuen.'],
        'Close the code'=>['Zamknij kod','Code schließen'],
        'Manual entry (if the camera does not work)'=>['Wpisanie ręczne (gdy aparat nie działa)','Manuelle Eingabe (wenn die Kamera nicht funktioniert)'],
        'Store address'=>['Adres sklepu','Shop-Adresse'],
        'Key'=>['Klucz','Schlüssel'],
        'Phone'=>['Telefon','Telefon'],
        'Added'=>['Dodano','Hinzugefügt'],
        'Last seen'=>['Ostatnio widziany','Zuletzt gesehen'],
        'Access'=>['Dostęp','Zugriff'],
        'Waiting for the scan until %s'=>['Czeka na zeskanowanie do %s','Wartet auf das Scannen bis %s'],
        'Never'=>['Nigdy','Nie'],
        'app %s'=>['aplikacja %s','App %s'],
        'by %s'=>['dodał(a): %s','von %s'],
        'Disabled: %s no longer has shop manager rights.'=>['Wyłączony: %s nie ma już uprawnień kierownika sklepu.','Deaktiviert: %s hat keine Shop-Manager-Rechte mehr.'],
        'Disabled: the user who added it no longer exists.'=>['Wyłączony: osoba, która go dodała, już nie istnieje.','Deaktiviert: Die Person, die es hinzugefügt hat, existiert nicht mehr.'],
        'Disabled: the dashboard is for administrators only and %s is not one.'=>['Wyłączony: pulpit jest tylko dla administratorów, a %s nim nie jest.','Deaktiviert: Das Dashboard ist nur für Administratoren, und %s ist keiner.'],
        'buyer data visible'=>['dane kupujących widoczne','Käuferdaten sichtbar'],
        'buyer data hidden'=>['dane kupujących ukryte','Käuferdaten verborgen'],
        'no amounts'=>['bez kwot','ohne Beträge'],
        'all modules'=>['wszystkie moduły','alle Module'],
        'modules: %s'=>['moduły: %s','Module: %s'],
        'no modules'=>['bez modułów','keine Module'],
        'no access to: %s'=>['bez dostępu do: %s','kein Zugriff auf: %s'],
        'Change what it sees'=>['Zmień, co widzi','Ändern, was es sieht'],
        'Save'=>['Zapisz','Speichern'],
        'Revoke access'=>['Odbierz dostęp','Zugriff entziehen'],
        'The phone stops working immediately and this cannot be undone. To connect it again, create a new QR code.'=>['Telefon przestanie działać od razu i nie da się tego cofnąć. Żeby podłączyć go znowu, utwórz nowy kod QR.','Das Telefon funktioniert sofort nicht mehr, und das lässt sich nicht rückgängig machen. Um es wieder zu verbinden, erstellen Sie einen neuen QR-Code.'],
        'Yes, revoke access'=>['Tak, odbierz dostęp','Ja, Zugriff entziehen'],
        'Choose what the phone sees.'=>['Wybierz, co telefon ma widzieć.','Wählen Sie, was das Telefon sieht.'],
        'Could not save. Try again.'=>['Nie udało się zapisać. Spróbuj ponownie.','Speichern fehlgeschlagen. Versuchen Sie es erneut.'],
        'Only the person who added this phone or an administrator can change what it sees.'=>['Zakres telefonu zmienia osoba, która go dodała, albo administrator.','Nur die Person, die dieses Telefon hinzugefügt hat, oder ein Administrator kann ändern, was es sieht.'],
        'The QR code could not be drawn. Enter the address and the key by hand (below).'=>['Nie udało się narysować kodu QR. Wpisz adres i klucz ręcznie (poniżej).','Der QR-Code konnte nicht gezeichnet werden. Geben Sie Adresse und Schlüssel manuell ein (unten).'],
        'It will work again when %s gets the rights back; to remove it for good, revoke access.'=>['Zacznie działać znowu, gdy %s odzyska uprawnienia; żeby usunąć go na stałe, odbierz dostęp.','Es funktioniert wieder, sobald %s die Rechte zurückerhält; um es endgültig zu entfernen, entziehen Sie den Zugriff.'],
        'Limited by the rights of %1$s: no access to %2$s.'=>['Ograniczone uprawnieniami konta %1$s: bez dostępu do: %2$s.','Eingeschränkt durch die Rechte von %1$s: kein Zugriff auf %2$s.'],
        'system'=>['system','System'],
        'user no. %d (deleted)'=>['użytkownik nr %d (usunięty)','Benutzer Nr. %d (gelöscht)'],
        'removed: the account that added it was deleted'=>['usunięto: konto, które go dodało, zostało usunięte','entfernt: Das Konto, das es hinzugefügt hat, wurde gelöscht'],
        'replaced by a new code with the same name'=>['zastąpiony nowym kodem o tej samej nazwie','durch einen neuen Code mit demselben Namen ersetzt'],
        'Access revoked.'=>['Dostęp odebrany.','Zugriff entzogen.'],
        'Get the app'=>['Pobierz aplikację','App herunterladen'],
        'Your store dashboard on an Android phone.'=>['Pulpit twojego sklepu na telefonie z Androidem.','Das Dashboard Ihres Shops auf einem Android-Telefon.'],
        'View only: nothing in the store can be changed from the phone.'=>['Tylko podgląd: z telefonu nic w sklepie nie zmienisz.','Nur Ansicht: Vom Telefon aus lässt sich im Shop nichts ändern.'],
        'The phone connects only to your store, never through mgoms.pl.'=>['Telefon łączy się tylko z twoim sklepem, nigdy przez mgoms.pl.','Das Telefon verbindet sich nur mit Ihrem Shop, nie über mgoms.pl.'],
        'Your phones'=>['Twoje telefony','Ihre Telefone'],
        'Your computers'=>['Twoje komputery','Ihre Computer'],
        'No computers yet.'=>['Nie ma jeszcze komputerów.','Noch keine Computer.'],
        'Add a computer to connect the MG OMS Desktop app.'=>['Dodaj komputer, żeby połączyć aplikację MG OMS Desktop.','Fügen Sie einen Computer hinzu, um die App MG OMS Desktop zu verbinden.'],
        'Computer'=>['Komputer','Computer'],
        'Add computer'=>['Dodaj komputer','Computer hinzufügen'],
        'Name it, choose what it sees and enter the key in the app.'=>['Nazwij go, wybierz, co widzi, i wpisz klucz w aplikacji.','Benennen Sie ihn, wählen Sie, was er sieht, und geben Sie den Schlüssel in der App ein.'],
        'Computer name'=>['Nazwa komputera','Name des Computers'],
        'e.g. Office laptop'=>['np. Laptop w biurze','z. B. Büro-Laptop'],
        'Create key'=>['Utwórz klucz','Schlüssel erstellen'],
        'What the computer sees'=>['Co widzi komputer','Was der Computer sieht'],
        'Show buyer data to this computer'=>['Pokaż temu komputerowi dane kupujących','Diesem Computer Käuferdaten zeigen'],
        'Enter the computer name.'=>['Wpisz nazwę komputera.','Geben Sie den Namen des Computers ein.'],
        'Choose what the computer sees.'=>['Wybierz, co widzi komputer.','Wählen Sie, was der Computer sieht.'],
        'Computer settings saved.'=>['Zapisano ustawienia komputera.','Computereinstellungen gespeichert.'],
        'This computer no longer exists.'=>['Tego komputera już nie ma.','Diesen Computer gibt es nicht mehr.'],
        'Too many devices (phones and computers). Revoke access for unused ones first.'=>['Za dużo urządzeń (telefony i komputery). Najpierw odbierz dostęp nieużywanym.','Zu viele Geräte (Telefone und Computer). Entziehen Sie zuerst ungenutzten den Zugriff.'],
        'The app on that computer removes this store the next time it connects. If the computer does not connect within 30 days, remove the store in the app by hand.'=>['Aplikacja na tym komputerze usunie ten sklep przy następnym połączeniu. Jeśli komputer nie połączy się w ciągu 30 dni, usuń sklep w aplikacji ręcznie.','Die App auf diesem Computer entfernt diesen Shop bei der nächsten Verbindung. Verbindet sich der Computer nicht innerhalb von 30 Tagen, entfernen Sie den Shop in der App von Hand.'],
        'The computer stops working immediately and this cannot be undone. To connect it again, create a new key.'=>['Komputer od razu przestaje działać i nie da się tego cofnąć. Żeby połączyć go ponownie, utwórz nowy klucz.','Der Computer funktioniert sofort nicht mehr, und das lässt sich nicht rückgängig machen. Um ihn erneut zu verbinden, erstellen Sie einen neuen Schlüssel.'],
        'Only the person who added this computer or an administrator can revoke its access.'=>['Dostęp temu komputerowi odbiera tylko osoba, która go dodała, albo administrator.','Den Zugriff dieses Computers kann nur die Person entziehen, die ihn hinzugefügt hat, oder ein Administrator.'],
        'Only the person who added this computer or an administrator can change what it sees.'=>['To, co widzi ten komputer, zmienia tylko osoba, która go dodała, albo administrator.','Was dieser Computer sieht, kann nur die Person ändern, die ihn hinzugefügt hat, oder ein Administrator.'],
        'Only the person who added this computer or an administrator can change what it sees or revoke its access.'=>['To, co widzi ten komputer, zmienia i dostęp mu odbiera tylko osoba, która go dodała, albo administrator.','Was dieser Computer sieht, kann nur die Person ändern oder ihm den Zugriff entziehen, die ihn hinzugefügt hat, oder ein Administrator.'],
        'Waiting for the app until %s'=>['Czeka na aplikację do %s','Wartet auf die App bis %s'],
        'Close the key'=>['Zamknij klucz','Schlüssel schließen'],
        'The key has expired. Create a new one.'=>['Klucz wygasł. Utwórz nowy.','Der Schlüssel ist abgelaufen. Erstellen Sie einen neuen.'],
        'Unused computers expire after 90 days. A computer also stops working when the person who added it loses shop manager rights.'=>['Nieużywane komputery wygasają po 90 dniach. Komputer przestaje działać także wtedy, gdy osoba, która go dodała, straci uprawnienia kierownika sklepu.','Ungenutzte Computer laufen nach 90 Tagen ab. Ein Computer funktioniert auch nicht mehr, wenn die Person, die ihn hinzugefügt hat, die Shop-Manager-Rechte verliert.'],
        'Log of phones and computers'=>['Dziennik telefonów i komputerów','Protokoll der Telefone und Computer'],
        'MG OMS Desktop: the app for working with your store on a computer, coming soon.'=>['MG OMS Desktop: aplikacja do pracy ze sklepem na komputerze, wkrótce.','MG OMS Desktop: die App für die Arbeit mit Ihrem Shop am Computer, demnächst.'],
        'View, and packing or changes of store data only when you allow them for a computer and a profile.'=>['Podgląd, a pakowanie i zmiany danych sklepu tylko wtedy, gdy pozwolisz na nie komputerowi i profilowi.','Ansicht; Verpacken und Änderungen von Shopdaten nur, wenn Sie sie einem Computer und einem Profil erlauben.'],
        'The computer connects only to your store, never through mgoms.pl.'=>['Komputer łączy się tylko z Twoim sklepem, nigdy przez mgoms.pl.','Der Computer verbindet sich nur mit Ihrem Shop, nie über mgoms.pl.'],
        'About MG OMS Desktop on mgoms.pl'=>['O MG OMS Desktop na mgoms.pl','Über MG OMS Desktop auf mgoms.pl'],
        'Enter this key in the MG OMS Desktop app'=>['Wpisz ten klucz w aplikacji MG OMS Desktop','Geben Sie diesen Schlüssel in der App MG OMS Desktop ein'],
        'The key is shown only once. Do not send it to anyone. If nobody uses it, it expires in:'=>['Klucz widać tylko raz. Nikomu go nie wysyłaj. Jeśli nikt go nie użyje, wygaśnie za:','Der Schlüssel wird nur einmal angezeigt. Senden Sie ihn an niemanden. Wird er nicht verwendet, läuft er ab in:'],
        'computer'=>['komputer','Computer'],
        'Settings saved.'=>['Zapisano ustawienia.','Einstellungen gespeichert.'],
        'MG OMS apps'=>['Aplikacje MG OMS','MG OMS Apps'],
        'Unused phones and computers expire after 90 days. A device also stops working when the person who added it loses shop manager rights.'=>['Nieużywane telefony i komputery wygasają po 90 dniach. Urządzenie przestaje działać także wtedy, gdy osoba, która je dodała, straci uprawnienia kierownika sklepu.','Ungenutzte Telefone und Computer laufen nach 90 Tagen ab. Ein Gerät funktioniert auch nicht mehr, wenn die Person, die es hinzugefügt hat, die Shop-Manager-Rechte verliert.'],
        'Store address and key'=>['Adres sklepu i klucz','Shop-Adresse und Schlüssel'],
        'No phones yet.'=>['Nie ma jeszcze telefonów.','Noch keine Telefone.'],
        'Without phones the store has no access point for the app.'=>['Bez telefonów sklep nie ma punktu dostępu dla aplikacji.','Ohne Telefone hat der Shop keinen Zugangspunkt für die App.'],
        'Name it, choose what it sees and scan the QR code in the app.'=>['Nazwij go, wybierz, co widzi, i zeskanuj kod QR w aplikacji.','Namen geben, auswählen, was es sieht, und den QR-Code in der App scannen.'],
        'Settings and log'=>['Ustawienia i dziennik','Einstellungen und Protokoll'],
        'Everything you see on the dashboard, without buyer data.'=>['Wszystko, co widzisz na pulpicie, bez danych kupujących.','Alles, was Sie im Dashboard sehen, ohne Käuferdaten.'],
        'Orders, products, pick list and store status, no amounts. Only MG Magazyn and MG Orders.'=>['Zamówienia, produkty, kompletacja i stan sklepu, bez kwot. Tylko MG Magazyn i MG Zamówienia.','Bestellungen, Produkte, Kommissionierliste und Shop-Status, ohne Beträge. Nur MG Magazyn und MG Orders.'],
        'You choose what it sees and which modules.'=>['Sam wybierasz, co widzi i które moduły.','Sie wählen, was es sieht und welche Module.'],
        'Store'=>['Sklep','Shop'],
        'Shop managers can revoke access of staff phones'=>['Kierownicy sklepu mogą odbierać dostęp telefonom pracowników','Shop-Manager können den Zugriff von Mitarbeitertelefonen entziehen'],
        'Off (default): a shop manager revokes only the phones they added. On: also phones added by other people without administrator rights. A phone added by an administrator is always revoked only by an administrator.'=>['Wyłączone (domyślnie): kierownik sklepu odbiera dostęp tylko telefonom, które sam dodał. Włączone: także telefonom dodanym przez inne osoby bez uprawnień administratora. Telefonowi dodanemu przez administratora dostęp odbiera zawsze tylko administrator.','Aus (Standard): Ein Shop-Manager entzieht nur den Telefonen den Zugriff, die er selbst hinzugefügt hat. Ein: auch Telefonen, die andere Personen ohne Administratorrechte hinzugefügt haben. Einem Telefon, das ein Administrator hinzugefügt hat, entzieht immer nur ein Administrator den Zugriff.'],
        'Only an administrator can change this setting.'=>['To ustawienie zmienia tylko administrator.','Diese Einstellung kann nur ein Administrator ändern.'],
        'Setting'=>['Ustawienie','Einstellung'],
        'shop managers can now revoke access of staff phones'=>['kierownicy sklepu mogą teraz odbierać dostęp telefonom pracowników','Shop-Manager können jetzt den Zugriff von Mitarbeitertelefonen entziehen'],
        'shop managers can no longer revoke access of staff phones'=>['kierownicy sklepu nie mogą już odbierać dostępu telefonom pracowników','Shop-Manager können den Zugriff von Mitarbeitertelefonen nicht mehr entziehen'],
        'Only the person who added this phone or an administrator can change what it sees or revoke its access.'=>['Zakres tego telefonu zmienia i dostęp mu odbiera osoba, która go dodała, albo administrator.','Was dieses Telefon sieht, ändert und seinen Zugriff entzieht nur die Person, die es hinzugefügt hat, oder ein Administrator.'],
        'Only the person who added this phone or an administrator can revoke its access.'=>['Dostęp temu telefonowi odbiera osoba, która go dodała, albo administrator.','Den Zugriff dieses Telefons entzieht nur die Person, die es hinzugefügt hat, oder ein Administrator.'],
        'The app on that phone removes this store the next time it connects. If the phone does not connect within 30 days, remove the store in the app by hand.'=>['Aplikacja na tym telefonie usunie ten sklep, gdy następnym razem się połączy. Jeśli telefon nie połączy się w ciągu 30 dni, usuń sklep w aplikacji ręcznie.','Die App auf diesem Telefon entfernt diesen Shop bei der nächsten Verbindung. Wenn sich das Telefon nicht innerhalb von 30 Tagen verbindet, entfernen Sie den Shop in der App manuell.'],
        'Phone settings saved.'=>['Zapisano ustawienia telefonu.','Telefoneinstellungen gespeichert.'],
        'Enter the phone name.'=>['Wpisz nazwę telefonu.','Geben Sie den Namen des Telefons ein.'],
        'Too many phones. Revoke access for unused phones first.'=>['Za dużo telefonów. Najpierw odbierz dostęp nieużywanym telefonom.','Zu viele Telefone. Entziehen Sie zuerst nicht genutzten Telefonen den Zugriff.'],
        'This phone no longer exists.'=>['Tego telefonu już nie ma.','Dieses Telefon gibt es nicht mehr.'],
        'Phone log'=>['Dziennik telefonów','Telefonprotokoll'],
        'added'=>['dodano','hinzugefügt'],
        'changed'=>['zmieniono','geändert'],
        'revoked'=>['odebrano dostęp','Zugriff entzogen'],
        'expired: the QR code was not scanned in 15 minutes'=>['wygasł: kod QR nie został zeskanowany w 15 minut','abgelaufen: Der QR-Code wurde nicht innerhalb von 15 Minuten gescannt'],
        'expired: unused for 90 days'=>['wygasł: nieużywany przez 90 dni','abgelaufen: 90 Tage nicht genutzt'],
        'Unused phones expire after 90 days. A phone also stops working when the person who added it loses shop manager rights.'=>['Telefon nieużywany przez 90 dni wygasa. Przestaje działać także, gdy osoba, która go dodała, straci uprawnienia kierownika sklepu.','Nicht genutzte Telefone laufen nach 90 Tagen ab. Ein Telefon funktioniert auch nicht mehr, wenn die Person, die es hinzugefügt hat, ihre Shop-Manager-Rechte verliert.'],
        // Teksty dla aplikacji (odpowiedzi API).
        'All good'=>['Wszystko w porządku','Alles in Ordnung'],
        'Needs attention: %d module'=>['Do uwagi: %d moduł','Zu beachten: %d Modul'],
        'Needs attention: %d modules'=>['Do uwagi: %d moduły','Zu beachten: %d Module'],
        'Needs attention: %d modules (many)'=>['Do uwagi: %d modułów','Zu beachten: %d Module'],
        'New order'=>['Nowe zamówienie','Neue Bestellung'],
        'New digital order'=>['Nowe zamówienie cyfrowe','Neue digitale Bestellung'],
        'Order paid: ready to ship'=>['Zamówienie opłacone: do wysłania','Bestellung bezahlt: versandbereit'],
        'Refund or cancellation'=>['Zwrot albo anulowanie','Erstattung oder Stornierung'],
        'WP-Cron is not running'=>['WP-Cron nie działa','WP-Cron läuft nicht'],
        'Task queue is stuck'=>['Kolejka zadań stoi','Aufgabenwarteschlange hängt'],
        'New order no. %s'=>['Nowe zamówienie nr %s','Neue Bestellung Nr. %s'],
        'New digital order no. %s (no packing)'=>['Nowe zamówienie cyfrowe nr %s (bez pakowania)','Neue digitale Bestellung Nr. %s (ohne Verpackung)'],
        'Order no. %s paid: ready to ship'=>['Zamówienie nr %s opłacone: do wysłania','Bestellung Nr. %s bezahlt: versandbereit'],
        'Order no. %s refunded'=>['Zwrot zamówienia nr %s','Bestellung Nr. %s erstattet'],
        'Order no. %s cancelled'=>['Zamówienie nr %s anulowane','Bestellung Nr. %s storniert'],
        'WP-Cron has not run for over an hour: scheduled tasks of WordPress and the modules are waiting.'=>['WP-Cron nie działa od ponad godziny: zaplanowane zadania WordPressa i modułów czekają.','WP-Cron läuft seit über einer Stunde nicht: geplante Aufgaben von WordPress und den Modulen warten.'],
        'WooCommerce task queue: %d tasks have been waiting for over an hour.'=>['Kolejka zadań WooCommerce: %d zadań czeka ponad godzinę.','WooCommerce-Aufgabenwarteschlange: %d Aufgaben warten seit über einer Stunde.'],
        'Buyer hidden'=>['Kupujący ukryty','Käufer verborgen'],
        'Module error: could not read its data.'=>['Błąd modułu: nie udało się odczytać jego danych.','Modulfehler: Daten konnten nicht gelesen werden.'],
    ];
    /** Telefon tego żądania (po sprawdzeniu klucza) i język odpowiedzi. */
    private static $device=null;
    /** [nagłówek klucza, wynik sprawdzenia] w tym żądaniu. */
    private static $checked=null;
    private static $lang=null;
    /** Czy kanał modułu jest w zakresie telefonu i z uprawnieniem konta (klucz: zakres, konto, moduł), w tym żądaniu. */
    private static $channels=[];
    /** Kolory i grupy stanów z MG Zamówienia (`mobile.statusy`) w tym żądaniu. */
    private static $status_info=null;
    /** Początek obsługi trasy (budżet czasu na funkcje modułów). */
    private static $started=null;
    /** Liczba zdarzeń zapisanych w tym żądaniu (limit przy masowych zmianach). */
    private static $recorded=0;
    private static $dir='';
    /** Klucz utworzony w tym żądaniu (pokazywany raz, nigdzie nie zapisywany). */
    private static $created=null;
    private static $notice='';
    /** 1.3.5: rodzaj urządzenia formularza, z którego jest komunikat (tekst telefonu albo komputera). */
    private static $notice_kind='telefon';

    /**
     * Start: panel zawsze, a trasy REST i haki zamówień tylko wtedy, gdy sklep ma telefon, który może jeszcze działać.
     * Znacznik MGOMS_Center::OPT_MOBILE_ON („aktywne do”, znacznik czasu) jest w opcjach wczytywanych na start,
     * więc sklep bez telefonów nie płaci za to żadnym zapytaniem (zasada 15).
     */
    public static function boot($dir){
        self::$dir=$dir;
        add_action('load-toplevel_page_'.MGOMS_Center::SLUG,[__CLASS__,'handle_post']);
        if(!MGOMS_Center::mobile_on())return;
        add_action('rest_api_init',[__CLASS__,'routes']);
        add_action('deleted_user',[__CLASS__,'on_deleted_user']);
        // Zdarzenia WooCommerce do powiadomień: zapisywane tylko wtedy, gdy sklep ma telefony.
        add_action('woocommerce_order_status_changed',[__CLASS__,'on_status'],20,4);
        add_action('woocommerce_new_order',[__CLASS__,'on_new_order'],20,2);
    }

    /* ===================== Teksty ===================== */

    public static function admin_lang(){
        $l=(string)(function_exists('determine_locale')?determine_locale():get_locale());
        return strncmp($l,'pl',2)===0?'pl':(strncmp($l,'de',2)===0?'de':'en');
    }
    /** Tekst w języku odpowiedzi API (Accept-Language) albo panelu; brak tłumaczenia = angielski. */
    public static function x($en,$lang=null){
        $lang=$lang??self::$lang??self::admin_lang();
        if($lang==='en'||!isset(self::TR[$en]))return $en;
        $t=self::TR[$en][$lang==='pl'?0:1];
        return $t!==''?$t:($lang==='de'?$en:$en);
    }
    private static function attention_text($n){
        if($n<1)return self::x('All good');
        $lang=self::$lang??self::admin_lang();
        $few=$n%10>=2&&$n%10<=4&&!($n%100>=12&&$n%100<=14);
        $key=$n===1?'Needs attention: %d module':(($lang!=='pl'||$few)?'Needs attention: %d modules':'Needs attention: %d modules (many)');
        return sprintf(self::x($key),$n);
    }
    /** Język odpowiedzi z nagłówka Accept-Language (pl, en, de); inaczej język sklepu. */
    public static function request_lang($req){
        $h=strtolower(trim((string)$req->get_header('accept_language')));
        foreach(preg_split('/\s*,\s*/',$h)?:[] as $part){
            $code=substr($part,0,2);
            if(isset(self::LOCALES[$code]))return $code;
        }
        $site=(string)get_locale();
        return strncmp($site,'pl',2)===0?'pl':(strncmp($site,'de',2)===0?'de':'en');
    }
    /** Tekst z modułu albo sklepu: bez HTML, jedna linia, z limitem (zasada 14: treść to dane). */
    public static function txt($s,$max=300){
        $s=wp_strip_all_tags(html_entity_decode(is_scalar($s)?(string)$s:'',ENT_QUOTES,'UTF-8'));
        return self::cut(trim((string)preg_replace('/\s+/u',' ',$s)),$max);
    }
    private static function cut($s,$max){
        return function_exists('mb_substr')?mb_substr($s,0,$max):substr($s,0,$max);
    }
    /** Wolny tekst z modułu: adresy e-mail zakryte (telefon nigdy nie dostaje e-maila), zakrywanie przed obcięciem do limitu. */
    private static function mtxt($s,$max){
        $s=preg_replace('/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/iu','…',self::txt($s,2000));
        return self::cut(is_string($s)?$s:'',$max);
    }
    /** Element danych modułu oznaczony jako wolny od kwot ('kwota' => false): tylko taki w całości widzi telefon bez prawa do kwot. */
    private static function safe($item){
        return is_array($item)&&array_key_exists('kwota',$item)&&$item['kwota']===false;
    }
    /**
     * Krótka etykieta z modułu (etykieta faktu, tekst wiersza, tytuł sekcji). Wartości bez oznaczenia telefon bez prawa do kwot
     * nie dostaje wcale; z etykiet bez oznaczenia dodatkowo wycinamy liczby z walutą (zabezpieczenie, nie gwarancja: umowa mówi,
     * że kwoty są tylko w polach wartości).
     */
    private static function label($text,$max,$safe,$s){
        $text=self::mtxt($text,2000);
        if(!$s['kwoty']&&!$safe)$text=self::scrub($text);
        return self::cut($text,$max);
    }
    /** Link z modułu albo sklepu: tylko pełny adres http(s) do tego sklepu (panel), do 500 znaków; inaczej pusty. */
    public static function link($u){
        if(!is_string($u)||$u===''||strlen($u)>500)return '';
        $u=esc_url_raw($u,['http','https']);
        $p=is_string($u)&&$u!==''?wp_parse_url($u):false;
        if(!is_array($p)||empty($p['host'])||!in_array(strtolower((string)($p['scheme']??'')),['http','https'],true)||isset($p['user'])||isset($p['pass']))return '';
        $host=static fn($x)=>strtolower((string)($x['host']??'').(isset($x['port'])?':'.$x['port']:''));
        foreach([home_url(),admin_url(),site_url()] as $own){
            $o=wp_parse_url($own);
            if(is_array($o)&&!empty($o['host'])&&$host($o)===$host($p))return $u;
        }
        return '';
    }
    /**
     * Usuwa kwoty z wolnego tekstu: liczbę z walutą (symbol, kod ISO, „zł”, „złotych”, „tys. zł”, zakres „100-200 zł”,
     * „PLN: 1234”) zamienia na „—”. Nie rusza liczb bez waluty („30 sek.”, „Microsoft 365”, „nr 123”). To zabezpieczenie
     * dla tekstu zdarzeń i etykiet, nie gwarancja: kwoty zapisanej słownie nie wykryje.
     */
    private static function scrub($s){
        static $re=null;
        if($re===null){
            $sym=function_exists('get_woocommerce_currency_symbol')?html_entity_decode((string)get_woocommerce_currency_symbol(),ENT_QUOTES,'UTF-8'):'';
            $code=function_exists('get_woocommerce_currency')?(string)get_woocommerce_currency():'';
            $iso='PLN|EUR|USD|GBP|CHF|CZK|SEK|NOK|DKK|HUF|RON|UAH|BGN|CAD|AUD|JPY|CNY';
            if(preg_match('/^[A-Z]{3}\z/',$code)&&strpos('|'.$iso.'|','|'.$code.'|')===false)$iso.='|'.$code;
            $symtok=($sym!==''&&!preg_match('/^\p{Sc}+\z/u',$sym))?'|(?<!\p{L})(?-i:'.preg_quote($sym,'/').')(?!\p{L})':'';
            $both='(?:\p{Sc}|(?<!\p{L})(?:(?-i:'.$iso.')|zł|zl|pln)(?!\p{L})'.$symtok.')';
            $after='(?<!\p{L})(?:zł(?:ot(?:y|e|ych|ego|ym|ymi|ówek|ówki))?|eur(?:o|os|ó)?|usd|gbp|chf|czk|huf|kč|(?-i:Ft)|kr|lei|dolar(?:y|ów|a|s)?|funt(?:y|ów|a)?|frank(?:i|ów|a)?|koron(?:a|y)?|hrywn(?:a|y|ie)|grosz(?:y|e)?|netto|brutto)(?!\p{L})';
            $sep='[\s\x{00A0}\x{202F}.,\'’]';
            $n='(?<!\d)(?<!\d'.$sep.')\d+(?:'.$sep.'\d+)*';
            $tail='(?:[.,]-)?(?:\s*(?:tys\.?|mln|mld|mio)(?!\p{L})|[km](?!\p{L}))?';
            $rn='(?:'.$n.'\s*[-–—]\s*)?'.$n;
            $suffix='[-+−]?(?:\('.$rn.'\)|'.$rn.')'.$tail.'\s*(?:'.$both.'|'.$after.')';
            $prefix='(?:\('.$both.'\)|'.$both.')\s*[:=]?\s*[-+−]?'.$n.$tail.'(?![\p{L}\p{N}])';
            $re='/(?:'.$suffix.'|'.$prefix.')/iu';
        }
        $out=preg_replace($re,'—',(string)$s);
        return is_string($out)?$out:'';
    }
    /**
     * 1.6.10: tekst notatki zamówienia albo uwagi kupującego. Zawsze bez adresów e-mail; dla urządzenia bez prawa do kwot
     * ($noamt) także bez kwot z walutą (scrub) i bez samych liczb z dwoma miejscami po przecinku („Refunded 12.00”, „pobranie 150,00”).
     * Czyszczenie przed obcięciem do limitu, żeby kwota przecięta limitem nie została w połowie. Daty (28.11.2026), godziny (10:00),
     * telefony i numery wersji zostają. To zabezpieczenie, nie gwarancja: kwoty słownie albo bez groszy („pobranie 150”) nie wykryje.
     */
    public static function note_text($s,$max,$noamt){
        $t=self::no_email(self::txt($s,2000));
        if($noamt){
            $t=self::scrub($t);
            $m=preg_replace('/(?<![\d.,])\d{1,3}(?:[ \x{00A0}\x{202F}.,\']?\d{3})*[.,]\d{2}(?!\d|[.,]\d)/u','—',$t);
            $t=is_string($m)?$m:'';
        }
        return self::cut($t,$max);
    }
    /** Tekst zdarzenia: bez adresów e-mail i kwot (powiadomienie widać na zablokowanym ekranie); czyszczenie przed obcięciem. */
    private static function event_text($s){
        return self::cut(self::scrub(self::mtxt($s,2000)),160);
    }
    /** Moduły dla aplikacji: tylko o poprawnym identyfikatorze; `center` i `woo` są zastrzeżone dla łącznika. */
    public static function modules($user_order=false,$which='menu'){
        $out=[];
        foreach(MGOMS_Center::modules($user_order,$which) as $id=>$m){
            if(preg_match('/^[a-z0-9_-]{1,40}\z/',(string)$id)&&!in_array((string)$id,['center','woo'],true))$out[$id]=$m;
        }
        return $out;
    }

    /* ===================== Telefony (dane) ===================== */

    /** Telefony z dołączonym „ostatnio widziany” (osobna opcja, którą zapisuje API). */
    public static function devices(){
        return self::merge_seen(get_option(self::OPT_DEVICES,[]),get_option(self::OPT_SEEN,[]));
    }
    /** 1.3.5: rodzaj urządzenia: 'komputer' albo 'telefon' (także urządzenie bez pola, sprzed 1.3.5). */
    public static function kind($d){ return is_array($d)&&($d['rodzaj']??'')==='komputer'?'komputer':'telefon'; }
    /** 1.4.0: urządzenie bieżącego żądania API (po sprawdzeniu klucza) i język odpowiedzi; dla części komputera (desktop.php). */
    public static function device(){ return self::$device; }
    public static function lang($l=null){ if($l!==null)self::$lang=$l===''?null:$l; return self::$lang; }
    /** Tekst panelu dla rodzaju urządzenia (dla komputera wariant z PC, potem tłumaczenie). */
    private static function kx($en,$kind){ return self::x($kind==='komputer'&&isset(self::PC[$en])?self::PC[$en]:$en); }
    /** Zakładka pulpitu dla rodzaju urządzenia. */
    private static function back($kind){ unset($kind); return MGOMS_Center::url().'&tab=apps'; }
    private static function merge_seen($d,$seen){
        $out=[];
        foreach(is_array($d)?$d:[] as $id=>$dev){
            if(!is_array($dev))continue;
            $s=is_array($seen)&&is_array($seen[$id]??null)?$seen[$id]:[];
            $dev['uzyty']=max((int)($dev['uzyty']??0),(int)($s['uzyty']??0));
            $dev['widziany']=max((int)($dev['widziany']??0),(int)($s['widziany']??0));
            if(!empty($s['aplikacja']))$dev['aplikacja']=(string)$s['aplikacja'];
            $out[$id]=$dev;
        }
        return $out;
    }
    /** Surowa wartość opcji prosto z bazy (null = nie ma), z pominięciem pamięci podręcznej: przy zmianie liczy się stan sprzed chwili. */
    public static function raw($option){
        global $wpdb;
        $v=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$option)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- świeży odczyt własnej opcji do zapisu „porównaj i zamień”
        return is_string($v)?$v:null;
    }
    public static function unpack($raw){
        $v=is_string($raw)?maybe_unserialize($raw):[];
        return is_array($v)?$v:[];
    }
    /**
     * Zapis „porównaj i zamień”: wartość trafia do bazy tylko wtedy, gdy od odczytu nikt jej nie zmienił (inaczej false i ponowienie
     * na świeżym odczycie). Działa na każdej bazie, bez blokad; własne opcje łącznika są bez autoload.
     */
    public static function swap($option,$old_raw,$value){
        global $wpdb;
        $new=maybe_serialize($value);
        if($old_raw===null){
            $ok=(int)$wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",$option,$new))===1; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- utworzenie własnej opcji bez nadpisania równoległego zapisu
        }elseif($old_raw===$new){
            $ok=true;
        }else{
            $ok=(int)$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",$new,$option,$old_raw))===1; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- zapis warunkowy własnej opcji (porównaj i zamień)
        }
        self::forget($option);
        return $ok;
    }
    /** Po zapisie z pominięciem funkcji opcji: pamięć podręczna WordPressa (także „tej opcji nie ma”) musi zapomnieć starą wartość. */
    public static function forget($option){
        wp_cache_delete($option,'options');
        $not=wp_cache_get('notoptions','options');
        if(is_array($not)&&isset($not[$option])){unset($not[$option]);wp_cache_set('notoptions',$not,'options');}
    }
    /**
     * Jedyna droga zmiany listy telefonów (dodanie, zakres, odebranie, sprzątanie): świeży odczyt, sama różnica, zapis warunkowy.
     * Dwa zapisy naraz (dwóch kierowników, sprzątanie przy wejściu na stronę) nie przywrócą odebranego telefonu ani szerszego zakresu.
     * $fn dostaje listę przez referencję (z dołączonym „ostatnio widziany”) i zwraca wpisy do dziennika ([] = bez zmian).
     * Zwraca listę po zmianie albo null, gdy zapis nie udał się mimo ponowień.
     */
    private static function mutate($fn){
        for($try=0;$try<6;$try++){
            $old=self::raw(self::OPT_DEVICES);
            $devices=self::merge_seen(self::unpack($old),self::unpack(self::raw(self::OPT_SEEN)));
            $entries=$fn($devices);
            if(!$entries)return $devices;
            if(!self::swap(self::OPT_DEVICES,$old,$devices))continue;
            $seen_raw=self::raw(self::OPT_SEEN);
            $seen=self::unpack($seen_raw);
            if(array_diff_key($seen,$devices))self::swap(self::OPT_SEEN,$seen_raw,array_intersect_key($seen,$devices));
            self::mark_active($devices);
            foreach($entries as $e)self::log($e[0],$e[1],$e[2]??'',$e[3]??null);
            return $devices;
        }
        return null;
    }
    /** Znacznik „aktywne do”: najpóźniejsza chwila, do której któryś telefon może jeszcze działać (kod 15 min, potem 90 dni od ostatniego użycia). */
    private static function mark_active($devices){
        $until=0;
        foreach($devices as $d){
            if(!is_array($d))continue;
            $last=max((int)($d['uzyty']??0),(int)($d['widziany']??0));
            $until=max($until,$last?$last+self::IDLE:(int)($d['utworzono']??0)+self::PENDING);
        }
        if($until>time())update_option(MGOMS_Center::OPT_MOBILE_ON,(string)$until,true);
        else delete_option(MGOMS_Center::OPT_MOBILE_ON);
    }
    /** Wpis w dzienniku telefonów (kto, kiedy, który telefon, co). $user=0 to wpis systemowy (wygaśnięcie, usunięte konto). */
    private static function log($action,$d,$info='',$user=null){
        $log=get_option(self::OPT_LOG,[]);
        $log=is_array($log)?$log:[];
        array_unshift($log,['t'=>time(),'u'=>$user===null?get_current_user_id():(int)$user,'a'=>$action,'id'=>(string)($d['id']??''),'n'=>self::txt($d['nazwa']??'',60),'i'=>self::txt($info,600)]+(self::kind($d)==='komputer'?['r'=>'komputer']:[]));
        update_option(self::OPT_LOG,array_slice($log,0,200),false);
    }
    /** Zakres nowego telefonu w formularzu („Pełny podgląd”, bez danych kupujących). */
    private static function default_scope(){
        return ['kwoty'=>true,'statystyki'=>true,'zamowienia'=>true,'produkty'=>true,'kompletacja'=>true,'stan'=>true,'dane_kupujacych'=>false,'dane_wysylki'=>false,'pakowanie'=>false,'stanowisko'=>false,'zapis'=>false,'moduly'=>null];
    }
    /**
     * Zapisany zakres telefonu. Brakujący albo uszkodzony przełącznik znaczy „nie” (zakres nigdy nie otwiera się sam,
     * także gdy przyszła wersja doda nowy przełącznik). Moduły: null = wszystkie (umowa), lista = tylko te, uszkodzony zapis = żaden.
     */
    public static function scope($d){
        $z=is_array($d['zakres']??null)?$d['zakres']:[];
        $s=[];
        foreach(self::SCOPES as $k)$s[$k]=!empty($z[$k])&&$z[$k]!=='0';
        $s['dane_kupujacych']=!empty($z['dane_kupujacych']);
        // 1.6.7 (właściciel 28.11.2026, „Tak, tak zrób”): „Dane do wysyłki” (adres, telefon, uwagi kupującego, notatki), tylko komputer, domyślnie nie.
        $s['dane_wysylki']=!empty($z['dane_wysylki']);
        // 1.4.0: uprawnienie komputera „pakowanie” (pierwszy zapis z aplikacji), domyślnie wyłączone; telefon nigdy go nie dostaje (bramka desktop.php).
        $s['pakowanie']=!empty($z['pakowanie']);
        // 1.4.0 (prośba czatu MG OMS Desktop 28.11.2026): komputer przypięty do trybu stanowiska (pełny ekran magazynu), domyślnie nie.
        $s['stanowisko']=!empty($z['stanowisko']);
        // 1.5.0 (#46): komputer może zmieniać dane sklepu przez zadania modułów; domyślnie nie, telefon nigdy.
        $s['zapis']=!empty($z['zapis']);
        $m=$z?($z['moduly']??null):[];
        $s['moduly']=$m===null?null:(is_array($m)?array_values(array_filter($m,'is_string')):[]);
        return $s;
    }
    /** Dlaczego telefon nie działa ('' = działa): kod nieużyty po 15 min, 90 dni bez użycia, osoba dodająca bez uprawnień. */
    private static function problem($d,$now=null){
        $now=$now??time();
        if(empty($d['uzyty'])&&$now-(int)($d['utworzono']??0)>self::PENDING)return 'pending';
        $last=max((int)($d['uzyty']??0),(int)($d['widziany']??0));
        if(!empty($d['uzyty'])&&$now-$last>self::IDLE)return 'idle';
        $u=get_userdata((int)($d['user']??0));
        if(!$u)return 'nouser';
        if(!user_can($u,'manage_woocommerce'))return 'nocap';
        if(get_option(MGOMS_Center::OPT_ACCESS,'shop')==='admin'&&!user_can($u,'manage_options'))return 'noadmin';
        return '';
    }
    private static function any_active(){
        foreach(self::devices() as $d)if(is_array($d)&&self::problem($d)==='')return true;
        return false;
    }
    /** Czy jest telefon chwilowo wyłączony (wróci sam): wtedy punkt istnieje jako bramka z odpowiedzią 403 `wylaczony`. */
    private static function any_disabled(){
        foreach(self::devices() as $d)if(is_array($d)&&in_array(self::problem($d),self::REVERSIBLE,true))return true;
        return false;
    }
    /** Wygasłe telefony (kod nieużyty, 90 dni) znikają z listy z wpisem systemowym w dzienniku. */
    private static function cleanup(){
        $out=self::mutate(static function(&$devices){
            $entries=[];
            foreach($devices as $id=>$d){
                $p=is_array($d)?self::problem($d):'pending';
                if($p==='pending'||$p==='idle'){
                    unset($devices[$id]);
                    $entries[]=[$p==='pending'?'expired_qr':'expired_idle',is_array($d)?$d:['id'=>(string)$id],'',0];
                }
            }
            return $entries;
        });
        return $out===null?self::devices():$out;
    }
    /** Odebrany telefon ma jeszcze 30 dni dostać 401 „klucz” (wtedy aplikacja usuwa sklep), także gdy był to ostatni telefon w sklepie. */
    private static function revoked_grace(){
        update_option(MGOMS_Center::OPT_MOBILE_REVOKED,(string)(time()+30*DAY_IN_SECONDS),true);
        return true;
    }
    /** Usunięte konto: jego telefony znikają od razu, z wpisem w dzienniku (identyfikator konta mógłby kiedyś trafić do innej osoby). */
    public static function on_deleted_user($user_id){
        try{
            $removed=false;
            self::mutate(static function(&$devices)use($user_id,&$removed){
                $entries=[];
                foreach($devices as $id=>$d)if(is_array($d)&&(int)($d['user']??0)===(int)$user_id){unset($devices[$id]);$entries[]=['user_deleted',$d,'',0];}
                $removed=(bool)$entries;
                return $entries;
            });
            if($removed)self::revoked_grace();
        }catch(Throwable $e){} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- usuwanie konta nie może się przez to zatrzymać
    }

    /* ===================== Panel „Telefony” ===================== */

    /**
     * Zakres zmienia osoba, która dodała telefon, albo administrator (telefon działa z uprawnieniami osoby dodającej).
     */
    private static function can_edit($d){
        return current_user_can('manage_options')||(int)($d['user']??0)===get_current_user_id();
    }
    /**
     * Dostęp odbiera osoba, która dodała telefon, albo administrator (decyzje właściciela 21.11.2026, testy penetracyjne Ł2).
     * Kierownik sklepu odbiera cudzy telefon tylko wtedy, gdy administrator włączył opcję OPT_STAFF_REVOKE, i tylko telefon pracownika
     * (dodany przez osobę bez manage_options); telefon dodany przez administratora odbiera zawsze tylko administrator.
     */
    private static function can_revoke($d){
        if(self::can_edit($d))return true;
        if(get_option(self::OPT_STAFF_REVOKE,'')!=='1'||!current_user_can('manage_woocommerce'))return false;
        $u=get_userdata((int)($d['user']??0));
        return !$u||!user_can($u,'manage_options');
    }
    /** Akcje panelu przed wysłaniem strony (nonce, uprawnienia). Nowy klucz zostaje tylko w pamięci tego żądania. */
    public static function handle_post(){
        if(!isset($_POST['mgoms_mobile_action']))return;
        if(!current_user_can('manage_woocommerce'))wp_die(esc_html(self::x('Only shop managers (manage_woocommerce) can add phones.')),403);
        check_admin_referer('mgoms_center_mobile');
        $action=sanitize_key(wp_unslash($_POST['mgoms_mobile_action']));
        self::$notice_kind=isset($_POST['mgoms_mobile_rodzaj'])&&sanitize_key(wp_unslash($_POST['mgoms_mobile_rodzaj']))==='komputer'?'komputer':'telefon';
        self::cleanup();
        if($action==='add'){
            $kind=self::$notice_kind;
            $name=isset($_POST['mgoms_mobile_name'])?self::txt(sanitize_text_field(wp_unslash($_POST['mgoms_mobile_name'])),60):'';
            if($name===''){self::$notice='Enter the phone name.';return;}
            $scope=self::scope_from_post('');
            if($scope===null){self::$notice='Choose what the phone sees.';return;}
            if($kind!=='komputer')$scope['pakowanie']=$scope['stanowisko']=$scope['zapis']=$scope['dane_wysylki']=false;
            $id=bin2hex(random_bytes(6));
            $secret=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
            $now=time();
            $new=['id'=>$id,'hash'=>hash('sha256',$secret),'nazwa'=>$name,'user'=>get_current_user_id(),'utworzono'=>$now,'uzyty'=>0,'widziany'=>0,'aplikacja'=>'','zakres'=>$scope,'rodzaj'=>$kind];
            $full=false;
            $done=self::mutate(static function(&$devices)use($new,$id,$kind,&$full){
                $entries=[];
                // Ponowne wysłanie formularza (odświeżenie, podwójne kliknięcie): nowy kod zastępuje nieużyty telefon tej osoby o tej samej nazwie.
                foreach($devices as $old_id=>$d)if(is_array($d)&&empty($d['uzyty'])&&(int)($d['user']??0)===$new['user']&&(string)($d['nazwa']??'')===$new['nazwa']&&self::kind($d)===$kind){unset($devices[$old_id]);$entries[]=['replaced',$d];}
                if(isset($devices[$id])||count($devices)>=self::MAX_DEVICES){$full=true;return [];}
                $devices[$id]=$new;
                $entries[]=['added',$new,self::scope_summary($new['zakres'],$kind)];
                return $entries;
            });
            if($full){self::$notice='Too many phones. Revoke access for unused phones first.';return;}
            if($done===null||!isset($done[$id])){self::$notice='Could not save. Try again.';return;}
            self::$created=['key'=>'mgm1_'.$id.'_'.$secret,'left'=>self::PENDING,'name'=>$name,'rodzaj'=>$kind];
            return;
        }
        $id=isset($_POST['mgoms_mobile_id'])?preg_replace('/[^a-f0-9]/','',(string)sanitize_text_field(wp_unslash($_POST['mgoms_mobile_id']))):'';
        $id=is_string($id)?$id:'';
        if($action==='revoke'){
            $missing=false;
            $denied=false;
            $kind='telefon';
            $done=self::mutate(static function(&$devices)use($id,&$missing,&$denied,&$kind){
                if($id===''||!isset($devices[$id])){$missing=true;return [];}
                $kind=self::kind($devices[$id]);
                if(!self::can_revoke($devices[$id])){$denied=true;return [];}
                $d=$devices[$id];
                unset($devices[$id]);
                return [['revoked',$d]];
            });
            // „Dostęp odebrany” dopiero po potwierdzeniu, że telefonu nie ma już w zapisanej liście.
            if($missing){self::$notice='This phone no longer exists.';return;}
            if($denied){self::$notice='Only the person who added this phone or an administrator can revoke its access.';return;}
            if($done===null||isset($done[$id])){self::$notice='Could not save. Try again.';return;}
            self::revoked_grace();
            wp_safe_redirect(self::back($kind).'&mgoms_mobile=revoked&mgoms_urz='.$kind.'#'.self::anchor($kind));
            exit;
        }
        if($action==='staff_revoke'){
            if(!current_user_can('manage_options')){self::$notice='Only an administrator can change this setting.';return;}
            $on=!empty($_POST['mgoms_mobile_staff_revoke']);
            if((get_option(self::OPT_STAFF_REVOKE,'')==='1')!==$on){
                if($on)update_option(self::OPT_STAFF_REVOKE,'1',false);
                else delete_option(self::OPT_STAFF_REVOKE);
                self::log($on?'staff_revoke_on':'staff_revoke_off',['id'=>'','nazwa'=>self::x('Setting')]);
            }
            wp_safe_redirect(self::back('').'&mgoms_mobile=saved#mgoms-apps-log');
            exit;
        }
        if($action==='edit'){
            $scope=self::scope_from_post($id);
            if($scope===null){self::$notice='Choose what the phone sees.';return;}
            $state='';
            $kind='telefon';
            $done=self::mutate(static function(&$devices)use($id,$scope,&$state,&$kind){
                if($id===''||!isset($devices[$id])){$state='missing';return [];}
                $kind=self::kind($devices[$id]);
                if(!self::can_edit($devices[$id])){$state='denied';return [];}
                $sc=$scope;
                if($kind!=='komputer')$sc['pakowanie']=$sc['stanowisko']=$sc['zapis']=$sc['dane_wysylki']=false;
                if(self::scope($devices[$id])===self::scope(['zakres'=>$sc])){$state='same';return [];}
                $devices[$id]['zakres']=$sc;
                return [['changed',$devices[$id],self::scope_summary($sc,$kind)]];
            });
            if($state==='missing'){self::$notice='This phone no longer exists.';return;}
            if($state==='denied'){self::$notice='Only the person who added this phone or an administrator can change what it sees.';return;}
            if($done===null){self::$notice='Could not save. Try again.';return;}
            wp_safe_redirect(self::back($kind).'&mgoms_mobile=saved&mgoms_urz='.$kind.'#'.self::anchor($kind));
            exit;
        }
    }
    /**
     * Zakres z formularza. Wynik to wzór ORAZ przełączniki: wygrywa wariant węższy, także gdy skrypt panelu nie zadziałał.
     * „Wszystkie moduły” (także dodane później) tylko wtedy, gdy wybrano to wprost i żaden moduł nie jest odznaczony.
     * Nieznany albo brakujący wzór: null (nic nie zapisujemy).
     */
    private static function scope_from_post($suffix){
        $f=static function($name)use($suffix){$k='mgoms_mobile_'.$name.($suffix!==''?'_'.$suffix:'');return isset($_POST[$k])?wp_unslash($_POST[$k]):null;}; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce sprawdza handle_post(); wartości czyszczone niżej
        $wzor=is_scalar($f('wzor'))?sanitize_key((string)$f('wzor')):'';
        if(!in_array($wzor,['pelny','magazyn','wlasny'],true))return null;
        $known=array_map('strval',array_keys(self::modules()));
        $s=[];
        foreach(self::SCOPES as $k)$s[$k]=!empty($f($k))&&!($wzor==='magazyn'&&in_array($k,['kwoty','statystyki'],true));
        $picked=is_array($f('moduly'))?array_map('sanitize_key',array_filter((array)$f('moduly'),'is_scalar')):[];
        $all=is_scalar($f('wszystkie'))&&(string)$f('wszystkie')==='1'&&!array_diff($known,$picked);
        if($wzor==='magazyn'){
            $template=array_values(array_intersect(['magazyn','zamowienia'],$known));
            $s['moduly']=$all?$template:array_values(array_intersect($template,$picked));
        }else{
            $s['moduly']=$all?null:array_values(array_intersect($known,$picked));
        }
        $s['dane_kupujacych']=!empty($f('dane'));
        $s['dane_wysylki']=!empty($f('wysylka'));
        $s['pakowanie']=!empty($f('pakowanie'));
        $s['stanowisko']=!empty($f('stanowisko'));
        $s['zapis']=!empty($f('zapis'));
        return $s;
    }
    /** Opis zakresu do listy i dziennika; zgoda na dane kupujących na początku (w dzienniku musi być widać, kiedy ją włączono). */
    private static function scope_summary($s,$kind='telefon'){
        $s=self::scope(['zakres'=>$s]);
        $parts=[self::x($s['dane_kupujacych']?'buyer data visible':'buyer data hidden')];
        // 1.6.7: dla komputera zawsze stan „Dane do wysyłki” (w dzienniku widać, kto i kiedy je włączył albo wyłączył).
        if($kind==='komputer')$parts[]=self::x($s['dane_wysylki']?'shipping data visible':'shipping data hidden');
        $off=[];
        if(!$s['kwoty'])$parts[]=self::x('no amounts');
        if($s['pakowanie'])$parts[]=self::x('packing allowed');
        if($s['stanowisko'])$parts[]=self::x('workstation mode');
        if($s['zapis'])$parts[]=self::x('changes allowed');
        foreach(self::SCOPE_NAMES as $k=>$label)if(!$s[$k])$off[]=self::x($label);
        if($off)$parts[]=sprintf(self::x('no access to: %s'),implode(', ',$off));
        if($s['moduly']===null)$parts[]=self::x('all modules');
        elseif(!$s['moduly'])$parts[]=self::x('no modules');
        else{
            $mods=self::modules();
            $parts[]=sprintf(self::x('modules: %s'),implode(', ',array_map(static fn($id)=>isset($mods[$id])?self::txt($mods[$id]['name'],40):$id,$s['moduly'])));
        }
        return implode(' · ',$parts);
    }
    private static function rest_base(){ return rest_url(self::NS); }
    /** Treść kodu QR. Nazwa sklepu jest skracana, aż kod będzie wygodny do zeskanowania (w ostateczności bez nazwy). */
    private static function qr_payload($key,$shop){
        $base='mgoms-mobile://dodaj?v=1&u='.rawurlencode(untrailingslashit(self::rest_base())).'&k='.rawurlencode($key).'&n=';
        $cut=static fn($t,$n)=>function_exists('mb_substr')?mb_substr($t,0,$n):substr($t,0,$n);
        for($n=40;$n>0&&strlen($base.rawurlencode($cut($shop,$n)))>400;$n-=4);
        return $base.rawurlencode($n>0?$cut($shop,$n):'');
    }
    /** Kotwica części karty dla rodzaju urządzenia. */
    private static function anchor($kind){ return $kind==='komputer'?'mgoms-computers':'mgoms-phones'; }
    /**
     * Karta „Aplikacje MG OMS” w zakładce Ustawienia (1.3.5, decyzja właściciela „Propozycja A” 27.11.2026): część 📱 Telefon (MG OMS Mobile)
     * i część 💻 Komputer (MG OMS Desktop) w jednym mechanizmie kluczy, potem wspólne ustawienia i dziennik. Dawna zakładka „Aplikacja na telefon”
     * (1.3.2) przekierowuje tutaj, bo MG OMS Mobile 1.0 prowadzi do „Ustawienia → Telefony”.
     * Część komputera to pierwszy krok: pełne zarządzanie (konta pracowników, profile, zapis) przyjdzie z etapem 1 MG OMS Desktop 1.0.
     */
    public static function apps_card(){
        // 1.7.0 (makieta zaakceptowana przez właściciela 05.12.2026, notatki `makieta-pracownicy-2/`): menu sekcji z lewej zamiast zakładek u góry.
        echo '<section class="mgoms-apps" id="mgoms-apps"><h2 class="screen-reader-text">'.esc_html(self::x('MG OMS apps')).'</h2>';
        if(current_user_can('manage_woocommerce')){
            if(wp_parse_url(home_url(),PHP_URL_SCHEME)!=='https'&&!in_array((string)wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true))echo '<div class="notice notice-warning inline"><p>'.esc_html(self::x('This store does not use HTTPS, so the app will not connect. Enable HTTPS (SSL) for the store first.')).'</p></div>';
            $msg=isset($_GET['mgoms_mobile'])?sanitize_key(wp_unslash($_GET['mgoms_mobile'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko komunikat po przekierowaniu z zapisu
            $urz=isset($_GET['mgoms_urz'])&&sanitize_key(wp_unslash($_GET['mgoms_urz']))==='komputer'?'komputer':'telefon'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko rodzaj tekstu komunikatu
            if($msg==='revoked')echo '<div class="notice notice-success inline"><p>'.esc_html(self::x('Access revoked.')).' '.esc_html(self::kx('The app on that phone removes this store the next time it connects. If the phone does not connect within 30 days, remove the store in the app by hand.',$urz)).'</p></div>';
            if($msg==='saved')echo '<div class="notice notice-success inline"><p>'.esc_html(self::x('Settings saved.')).'</p></div>';
            if(self::$notice!=='')echo '<div class="notice notice-error inline"><p>'.esc_html(self::kx(self::$notice,self::$notice_kind)).'</p></div>';
        }
        // 1.5.0 (makieta zaakceptowana przez właściciela 28.11.2026): zakładki, legenda odczyt (niebieski) / zapis (czerwony).
        // Bez JavaScriptu wszystkie części są widoczne jedna pod drugą; zakładki to wtedy zwykłe odnośniki do części.
        $all=self::devices();
        $count=static fn($k)=>count(array_filter($all,static fn($d)=>self::kind($d)===$k));
        $accounts=class_exists('MGOMS_Orders_Api_Desktop',false)&&current_user_can('manage_options');
        $start=self::$created||self::$notice!==''?(self::$notice_kind==='komputer'||(self::$created['rodzaj']??'')==='komputer'?'mgoms-pane-computers':'mgoms-pane-phones'):($accounts?MGOMS_Orders_Api_Desktop::focus_pane():'');
        // 1.6.0 (makieta zaakceptowana przez właściciela 28.11.2026): Pracownicy, Profile i prawa, Komputery, Telefony, Dziennik i ustawienia.
        $tabs=[];
        if($accounts){
            $tabs['mgoms-pane-accounts']=['people','Employees',count(MGOMS_Orders_Api_Desktop::accounts_list()),'People'];
            $tabs['mgoms-pane-profiles']=['shield','Profiles and rights',count(MGOMS_Orders_Api_Desktop::profiles()),'People'];
        }
        $tabs['mgoms-pane-computers']=['computer','Computers',$count('komputer'),'Devices'];
        $tabs['mgoms-pane-phones']=['phone','Phones',$count('telefon'),'Devices'];
        $tabs['mgoms-pane-log']=['clock','Log and settings',null,'Other'];
        if(class_exists('MGOMS_Orders_Api',false)&&method_exists('MGOMS_Orders_Api','autoupdate_card'))MGOMS_Orders_Api::autoupdate_card();
        echo '<div class="mgoms-lay"><aside class="mgoms-side"><nav class="mgoms-apps-tabs" role="tablist" data-start="'.esc_attr($start).'" aria-label="'.esc_attr(self::x('MG OMS apps')).'">';
        $group='';
        foreach($tabs as $pane=>[$ico,$label,$n,$grp]){
            if($grp!==$group){$group=$grp;echo '<p class="mgoms-side-group" role="presentation">'.esc_html(self::x($grp)).'</p>';}
            echo '<a class="mgoms-side-item" href="#'.esc_attr($pane).'" role="tab" data-pane="'.esc_attr($pane).'"><span class="mgoms-side-ico">'.MGOMS_Center::svg($ico).'</span><span class="mgoms-side-label">'.esc_html(self::x($label)).'</span>'.($n!==null?'<span class="mgoms-side-state mgoms-apps-n">'.esc_html((string)$n).'</span>':'').'</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ikona to stały SVG
        }
        echo '</nav>';
        echo '<div class="mgoms-tour-bar"><span aria-hidden="true">🎓</span> <span><strong>'.esc_html(self::x('First time here?')).'</strong> '.esc_html(self::x('The tutorial shows in 7 steps where to add employees, computers and phones. It changes nothing.')).'</span> <button type="button" class="button" data-mgoms-tour>'.esc_html(self::x('Start the tutorial')).'</button></div></aside><div class="mgoms-body">';
        if($accounts){
            MGOMS_Orders_Api_Desktop::notices();
            echo '<div class="mgoms-apps-pane" id="mgoms-pane-accounts" role="tabpanel">';
            MGOMS_Orders_Api_Desktop::card_accounts();
            echo '</div><div class="mgoms-apps-pane" id="mgoms-pane-profiles" role="tabpanel">';
            echo MGOMS_Center::section_head('shield',self::x('Profiles and rights'),self::x('A profile says what the employee sees and what they may change in the store. The computer can only narrow it.')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- section_head escapuje
            echo '<p class="mgoms-apps-legend"><span><i class="is-read" aria-hidden="true"></i> '.esc_html(self::x('Read: what the employee sees')).'</span><span><i class="is-write" aria-hidden="true"></i> '.esc_html(self::x('Write: what the employee changes in the store')).'</span></p>';
            MGOMS_Orders_Api_Desktop::card_profiles();
            echo '</div>';
        }
        echo '<div class="mgoms-apps-pane" id="mgoms-pane-computers" role="tabpanel">'.MGOMS_Center::section_head('computer',self::x('Computers'),self::x('Computers with the MG OMS Desktop app: what they show and whether they may pack or change store data.')).'<div class="mgoms-apps-part">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- section_head escapuje
        self::panel('komputer');
        echo '</div></div><div class="mgoms-apps-pane" id="mgoms-pane-phones" role="tabpanel">'.MGOMS_Center::section_head('phone',self::x('Phones'),self::x('Phones with the MG OMS Mobile app: a read-only view of the store.')).'<div class="mgoms-apps-part">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- section_head escapuje
        self::panel('telefon');
        echo '</div></div>';
        echo '<div class="mgoms-apps-pane" id="mgoms-pane-log" role="tabpanel">'.MGOMS_Center::section_head('clock',self::x('Log and settings'),self::x('Who added, changed or revoked what, and the login settings of the apps.')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- section_head escapuje
        self::settings_log();
        if($accounts)MGOMS_Orders_Api_Desktop::card_settings();
        echo '</div></div></div></section>';
        self::tour();
        self::panel_script();
    }
    /**
     * Liczby do belki pulpitu (1.3.5): do wysłania (zamówienia w realizacji), sprzedaż dziś i wczoraj (te same stany sprzedaży co w aplikacji).
     * Dwie lekkie kwerendy na dobę i jeden licznik, pamięć podręczna 5 minut (zasada 15). Bez WooCommerce albo przy błędzie: null.
     */
    public static function head_stats(){
        if(!self::wc())return null;
        $day=wp_date('Y-m-d');
        $c=get_transient('mgoms_center_head');
        if(is_array($c)&&($c['d']??'')===$day)return $c;
        try{
            [$f,$t]=self::range('dzis');
            $a=self::sum_statuses((array)self::aggregate($f,$t),self::sales());
            [$f,$t]=self::range('wczoraj');
            $b=self::sum_statuses((array)self::aggregate($f,$t),self::sales());
            $c=['d'=>$day,'n'=>(int)$a[0],'s'=>(float)$a[1],'wn'=>(int)$b[0],'ws'=>(float)$b[1],'p'=>self::count_processing(),'hpos'=>self::hpos()];
        }catch(Throwable $e){
            return null;
        }
        set_transient('mgoms_center_head',$c,5*MINUTE_IN_SECONDS);
        return $c;
    }
    /** Ustawienia i dziennik telefonów i komputerów (wspólne dla obu części karty „Aplikacje MG OMS”, 1.3.5). */
    private static function settings_log(){
        if(!current_user_can('manage_woocommerce'))return;
        echo '<section class="mgoms-tile mgoms-phones-card is-extra" id="mgoms-apps-log"><h3>'.esc_html(self::x('Settings and log')).'</h3><p class="mgoms-muted">'.esc_html(self::x('Unused phones and computers expire after 90 days. A device also stops working when the person who added it loses shop manager rights.')).'</p>';
        if(current_user_can('manage_options')){
            echo '<form method="post" action="'.esc_url(self::back('').'#mgoms-apps-log').'" class="mgoms-phones-staff">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $action: esc_url
            wp_nonce_field('mgoms_center_mobile');
            echo '<input type="hidden" name="mgoms_mobile_action" value="staff_revoke"><p><label><input type="checkbox" name="mgoms_mobile_staff_revoke" value="1"'.checked(get_option(self::OPT_STAFF_REVOKE,''),'1',false).'> '.esc_html(self::x('Shop managers can revoke access of staff phones')).'</label><br><span class="mgoms-muted">'.esc_html(self::x('Off (default): a shop manager revokes only the phones they added. On: also phones added by other people without administrator rights. A phone added by an administrator is always revoked only by an administrator.')).'</span></p><p><button class="button">'.esc_html(self::x('Save')).'</button></p></form>';
        }
        $log=get_option(self::OPT_LOG,[]);
        if(is_array($log)&&$log){
            $labels=['added'=>'added','changed'=>'changed','revoked'=>'revoked','expired_qr'=>'expired: the QR code was not scanned in 15 minutes','expired_idle'=>'expired: unused for 90 days','user_deleted'=>'removed: the account that added it was deleted','replaced'=>'replaced by a new code with the same name','staff_revoke_on'=>'shop managers can now revoke access of staff phones','staff_revoke_off'=>'shop managers can no longer revoke access of staff phones'];
            echo '<details class="mgoms-phones-log"><summary>'.esc_html(self::x('Log of phones and computers')).'</summary><ul>';
            foreach($log as $e){
                if(!is_array($e))continue;
                $uid=(int)($e['u']??0);
                $u=$uid?get_userdata($uid):null;
                $author=$uid===0?self::x('system'):($u?$u->display_name:sprintf(self::x('user no. %d (deleted)'),$uid));
                echo '<li>'.esc_html(wp_date(get_option('date_format').' '.get_option('time_format'),(int)($e['t']??0))).' · <strong>'.esc_html((string)($e['n']??'')).'</strong>'.(($e['r']??'')==='komputer'?' <span class="mgoms-muted">('.esc_html(self::x('computer')).')</span>':'').': '.esc_html(self::x($labels[$e['a']??'']??'changed')).' · '.esc_html($author).(!empty($e['i'])?' <span class="mgoms-muted">('.esc_html((string)$e['i']).')</span>':'').'</li>';
            }
            echo '</ul></details>';
        }
        echo '</section>';
    }
    /** Jedna część karty „Aplikacje MG OMS”: telefon albo komputer (pobierz aplikację, lista urządzeń, dodaj urządzenie). */
    public static function panel($kind='telefon'){
        $kind=$kind==='komputer'?'komputer':'telefon';
        $pc=$kind==='komputer';
        $kt=static fn($en)=>self::kx($en,$kind);
        // 1.3.2: zakładka „Aplikacja na telefon” w kartach (polecenie właściciela 22.11.2026): pobierz aplikację, twoje telefony, dodaj telefon, ustawienia i dziennik.
        // 1.3.5: zakładka „Aplikacja na komputer” w tym samym wyglądzie; na razie tylko strona „wkrótce” na mgoms.pl (pierwszy krok, pełna zakładka z MG OMS Desktop 1.0).
        echo '<div class="mgoms-phones'.($pc?' mgoms-desktop':'').'" id="'.esc_attr(self::anchor($kind)).'">';
        if($pc){
            echo '<section class="mgoms-tile mgoms-phones-card mgoms-phones-get"><div class="mgoms-phones-get-text"><h3>'.esc_html(self::x('Get the app')).' <span class="mgoms-phones-app">MG OMS Desktop</span></h3><ul class="mgoms-phones-points">';
            foreach(['MG OMS Desktop: the app for working with your store on a computer, coming soon.','View, and packing or changes of store data only when you allow them for a computer and a profile.','The computer connects only to your store, never through mgoms.pl.'] as $t)echo '<li>'.esc_html(self::x($t)).'</li>';
            echo '</ul><p><a class="button" href="'.esc_url(self::DESKTOP_URL).'" target="_blank" rel="noopener">'.esc_html(self::x('About MG OMS Desktop on mgoms.pl')).' ↗</a></p></div></section>';
        }else{
            echo '<section class="mgoms-tile mgoms-phones-card mgoms-phones-get"><div class="mgoms-phones-get-text"><h3>'.esc_html(self::x('Get the app')).' <span class="mgoms-phones-app">MG OMS Mobile</span></h3><ul class="mgoms-phones-points">';
        foreach(['Your store dashboard on an Android phone.','View only: nothing in the store can be changed from the phone.','The phone connects only to your store, never through mgoms.pl.'] as $t)echo '<li>'.esc_html(self::x($t)).'</li>';
        echo '</ul><p><a class="button button-primary" href="'.esc_url(self::PLAY_URL).'" target="_blank" rel="noopener">'.esc_html(self::x('Get the app on Google Play')).' ↗</a></p></div>';
        // Kod do Google Play chowamy, gdy na ekranie jest kod z kluczem: dwa kody obok siebie mylą skaner.
        if(!self::$created)echo '<figure class="mgoms-phones-play">'.self::qr_svg(self::PLAY_URL,112).'<figcaption class="mgoms-muted">'.esc_html(self::x('Scan to open Google Play')).'</figcaption></figure>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG z qr_svg(): tylko liczby i stałe znaczniki
        echo '</section>';
        }
        if(!current_user_can('manage_woocommerce')){echo '<p class="mgoms-muted">'.esc_html(self::x('Only shop managers (manage_woocommerce) can add phones.')).'</p></div>';return;}
        $all=self::cleanup();
        // Każda zakładka pokazuje swoje urządzenia; znacznik „aktywne do” liczy się ze wszystkich.
        $devices=array_filter($all,static fn($d)=>self::kind($d)===$kind);
        // Znacznik „aktywne do” ma zgadzać się z listą i być wczytywany na start (gdyby inne narzędzie wyłączyło mu autoload, punkt dla aplikacji zniknąłby po cichu).
        self::mark_active($all);
        if($all&&function_exists('wp_set_option_autoload'))wp_set_option_autoload(MGOMS_Center::OPT_MOBILE_ON,true);
        if(self::$created&&(string)(self::$created['rodzaj']??'telefon')===$kind){
            $c=self::$created;
            // Komputer nie skanuje kodu: od razu adres i klucz do wpisania (bez kodu QR).
            $svg=$pc?'':self::qr_svg(self::qr_payload($c['key'],self::txt(get_bloginfo('name'),40)),300);
            echo '<div class="mgoms-phones-new" data-left="'.esc_attr((string)(int)$c['left']).'">'.($pc?'':'<div class="mgoms-phones-code">'.$svg.'</div>').'<div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG z qr_svg(): tylko liczby i stałe znaczniki
            echo '<h4>'.esc_html(self::x($pc?'Enter this key in the MG OMS Desktop app':'Scan this code in the MG OMS Mobile app')).': '.esc_html($c['name']).'</h4>';
            if($svg===''&&!$pc)echo '<p class="mgoms-phones-off">'.esc_html(self::x('The QR code could not be drawn. Enter the address and the key by hand (below).')).'</p>';
            echo '<p>'.esc_html(self::x($pc?'The key is shown only once. Do not send it to anyone. If nobody uses it, it expires in:':'The code is shown only once and contains the phone key. Do not photograph it or send it to anyone. If nobody scans it, it expires in:')).' <strong class="mgoms-phones-timer">15:00</strong></p>';
            echo '<details class="mgoms-phones-manual"'.($svg===''?' open':'').'>'.'<summary>'.esc_html(self::x($pc?'Store address and key':'Manual entry (if the camera does not work)')).'</summary><p><label>'.esc_html(self::x('Store address')).'<br><input type="text" readonly class="large-text code" value="'.esc_attr(untrailingslashit(self::rest_base())).'"></label></p><p><label>'.esc_html(self::x('Key')).'<br><input type="text" readonly class="large-text code" value="'.esc_attr($c['key']).'"></label></p></details>';
            echo '<p><button type="button" class="button mgoms-phones-close">'.esc_html($kt('Close the code')).'</button></p></div>';
            echo '<p class="mgoms-phones-expired" hidden>'.esc_html($kt('The code has expired. Create a new one.')).'</p></div>';
            // Klucz żyje tylko do wypisania tej strony.
            self::$created=null;
            $shown=true;
        }
        $action=esc_url(self::back($kind).'#'.self::anchor($kind));
        $modules=self::modules();
        echo '<section class="mgoms-tile mgoms-phones-card mgoms-phones-mine"><h3>'.esc_html($kt('Your phones')).($devices?' <span class="mgoms-phones-count">'.esc_html((string)count($devices)).'</span>':'').'</h3>';
        if(!$devices)echo '<p class="mgoms-phones-empty"><strong>'.esc_html($kt('No phones yet.')).'</strong> '.esc_html($kt('Without phones the store has no access point for the app.')).'</p>';
        else{
            echo '<table class="widefat striped mgoms-phones-list"><thead><tr><th>'.esc_html($kt('Phone')).'</th><th>'.esc_html(self::x('Added')).'</th><th>'.esc_html(self::x('Last seen')).'</th><th>'.esc_html(self::x('Access')).'</th></tr></thead><tbody>';
            $fmt=get_option('date_format').' '.get_option('time_format');
            foreach($devices as $id=>$d){
                if(!is_array($d))continue;
                $user=get_userdata((int)$d['user']);
                $who=$user?$user->display_name:'—';
                $p=self::problem($d);
                $stored=self::scope($d);
                echo '<tr><td><strong>'.esc_html((string)$d['nazwa']).'</strong><br>'.self::pills($stored,$kind,self::scope_summary($d['zakres']??[],$kind)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pills(): każdy tekst przez esc_html/esc_attr
                if($p==='nocap')echo '<br><span class="mgoms-phones-off">'.esc_html(sprintf(self::x('Disabled: %s no longer has shop manager rights.'),$who)).' '.esc_html(sprintf(self::x('It will work again when %s gets the rights back; to remove it for good, revoke access.'),$who)).'</span>';
                elseif($p==='nouser')echo '<br><span class="mgoms-phones-off">'.esc_html(self::x('Disabled: the user who added it no longer exists.')).'</span>';
                elseif($p==='noadmin')echo '<br><span class="mgoms-phones-off">'.esc_html(sprintf(self::x('Disabled: the dashboard is for administrators only and %s is not one.'),$who)).' '.esc_html(sprintf(self::x('It will work again when %s gets the rights back; to remove it for good, revoke access.'),$who)).'</span>';
                else{
                    // Telefon nie widzi więcej niż konto, które go dodało (uprawnienia WooCommerce do zamówień, produktów i raportów).
                    $cut=[];
                    foreach(self::effective($stored,(int)$d['user']) as $k=>$v)if(isset(self::SCOPE_NAMES[$k])&&$stored[$k]&&!$v)$cut[]=self::x(self::SCOPE_NAMES[$k]);
                    if($cut)echo '<br><span class="mgoms-phones-off">'.esc_html(sprintf(self::x('Limited by the rights of %1$s: no access to %2$s.'),$who,implode(', ',$cut))).'</span>';
                }
                echo '</td><td>'.esc_html(wp_date($fmt,(int)$d['utworzono'])).'<br><span class="mgoms-muted">'.esc_html(sprintf(self::x('by %s'),$who)).'</span></td><td>';
                if(empty($d['uzyty']))echo esc_html(sprintf($kt('Waiting for the scan until %s'),wp_date(get_option('time_format'),(int)$d['utworzono']+self::PENDING)));
                else echo esc_html(wp_date($fmt,max((int)$d['uzyty'],(int)$d['widziany']))).((string)($d['aplikacja']??'')!==''?'<br><span class="mgoms-muted">'.esc_html(sprintf(self::x('app %s'),(string)$d['aplikacja'])).'</span>':'');
                echo '</td><td>';
                if(self::can_edit($d)){
                    echo '<details class="mgoms-phones-edit"><summary>'.esc_html(self::x('Change what it sees')).'</summary><form method="post" action="'.$action.'">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $action: esc_url
                    wp_nonce_field('mgoms_center_mobile');
                    echo '<input type="hidden" name="mgoms_mobile_rodzaj" value="'.esc_attr($kind).'"><input type="hidden" name="mgoms_mobile_action" value="edit"><input type="hidden" name="mgoms_mobile_id" value="'.esc_attr((string)$id).'">';
                    self::scope_fields($stored,$modules,(string)$id,$kind);
                    echo '<p><button class="button button-primary">'.esc_html(self::x('Save')).'</button></p></form></details>';
                }elseif(!self::can_revoke($d)){
                    // Cudzy telefon: zakres zmienia i dostęp odbiera tylko osoba, która go dodała, albo administrator (serwer sprawdza to też w handle_post()).
                    echo '<p class="mgoms-muted">'.esc_html($kt('Only the person who added this phone or an administrator can change what it sees or revoke its access.')).'</p></td></tr>';
                    continue;
                }else echo '<p class="mgoms-muted">'.esc_html($kt('Only the person who added this phone or an administrator can change what it sees.')).'</p>';
                // Odebranie w dwóch krokach bez JavaScriptu: najpierw opis skutku (nie da się cofnąć), potem właściwy przycisk.
                echo '<details class="mgoms-phones-revoke"><summary>'.esc_html(self::x('Revoke access')).'</summary><form method="post" action="'.$action.'"><p>'.esc_html($kt('The phone stops working immediately and this cannot be undone. To connect it again, create a new QR code.')).'</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $action: esc_url
                wp_nonce_field('mgoms_center_mobile');
                echo '<input type="hidden" name="mgoms_mobile_rodzaj" value="'.esc_attr($kind).'"><input type="hidden" name="mgoms_mobile_action" value="revoke"><input type="hidden" name="mgoms_mobile_id" value="'.esc_attr((string)$id).'"><button class="button button-link-delete">'.esc_html(self::x('Yes, revoke access')).'</button></form></details></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';
        // 3. Dodaj telefon: osobna karta; zwinięta, gdy telefony już są.
        echo '<section class="mgoms-tile mgoms-phones-card"><details class="mgoms-phones-add"'.(!$devices&&empty($shown)?' open':'').'><summary><span class="button button-primary">'.esc_html($kt('Add phone')).'</span> <span class="mgoms-muted">'.esc_html($kt('Name it, choose what it sees and scan the QR code in the app.')).'</span></summary><form method="post" action="'.$action.'">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $action: esc_url
        wp_nonce_field('mgoms_center_mobile');
        echo '<input type="hidden" name="mgoms_mobile_rodzaj" value="'.esc_attr($kind).'"><input type="hidden" name="mgoms_mobile_action" value="add"><p><label><strong>'.esc_html($kt('Phone name')).'</strong><br><input type="text" name="mgoms_mobile_name" maxlength="60" required class="regular-text" placeholder="'.esc_attr($kt('e.g. Marcin\'s Samsung')).'"></label></p>';
        self::scope_fields(self::default_scope(),$modules,'',$kind);
        echo '<p><button class="button button-primary">'.esc_html($kt('Create QR code')).'</button></p></form></details></section>';
        echo '</div>';
    }
    /** Przełączniki zakresu (wspólne dla „Dodaj telefon” i zmiany zakresu telefonu). */
    /**
     * 1.5.0: znaczki uprawnień urządzenia na liście: niebieskie odczyt, czerwone zapis, szare stanowisko; pełny opis w title.
     * Zwraca bezpieczny HTML (każdy tekst przez esc_html/esc_attr).
     */
    private static function pills($s,$kind,$summary){
        $read=[];
        $full=$s['moduly']===null&&!in_array(false,array_intersect_key($s,array_flip(self::SCOPES)),true);
        if($full)$read[]='Full view';
        else{
            foreach(['zamowienia'=>'Orders','produkty'=>'Products','kompletacja'=>'Pick list','statystyki'=>'Statistics','stan'=>'Store status','kwoty'=>'Amounts'] as $k=>$l)if(!empty($s[$k]))$read[]=$l;
            if(!$read)$read[]='Nothing';
        }
        if(!empty($s['dane_kupujacych']))$read[]='Buyer data';
        if($kind==='komputer'&&!empty($s['dane_wysylki']))$read[]='Shipping data';
        $out='<span class="mgoms-pills" title="'.esc_attr($summary).'">';
        foreach($read as $l)$out.='<span class="mgoms-pill is-read">👁 '.esc_html(self::x($l)).'</span>';
        if($kind==='komputer'){
            $w=0;
            if(!empty($s['pakowanie'])){$out.='<span class="mgoms-pill is-write">✎ '.esc_html(self::x('Packing')).'</span>';$w++;}
            if(!empty($s['zapis'])){$out.='<span class="mgoms-pill is-write">✎ '.esc_html(self::x('Changes')).'</span>';$w++;}
            if(!$w)$out.='<span class="mgoms-pill">'.esc_html(self::x('no changes')).'</span>';
            if(!empty($s['stanowisko']))$out.='<span class="mgoms-pill">🖥 '.esc_html(self::x('workstation mode')).'</span>';
        }
        return $out.'<span class="screen-reader-text">'.esc_html($summary).'</span></span>';
    }
    private static function scope_fields($s,$modules,$suffix,$kind='telefon'){
        $n=static fn($name)=>'mgoms_mobile_'.$name.($suffix!==''?'_'.$suffix:'');
        $full=$s['moduly']===null&&!in_array(false,array_intersect_key($s,array_flip(self::SCOPES)),true);
        $wzor=$full?'pelny':'wlasny';
        echo '<details class="mgoms-grp" open><summary><span aria-hidden="true">👁</span> '.esc_html(self::x('Read')).': '.esc_html(self::kx('What the phone sees',$kind)).'</summary><div class="mgoms-grp-body">';
        echo '<fieldset class="mgoms-option mgoms-phones-scope'.($wzor==='wlasny'?' is-custom':'').'"><legend class="screen-reader-text">'.esc_html(self::kx('What the phone sees',$kind)).'</legend><div class="mgoms-phones-tiles">';
        // Trzy kafelki; przełączniki tylko przy „Własny” (CSS :has i klasa is-custom ze skryptu; bez skryptu i tak działa wariant węższy).
        foreach(['pelny'=>['Full view','Everything you see on the dashboard, without buyer data.'],'magazyn'=>['Warehouse: no amounts','Orders, products, pick list and store status, no amounts. Only MG Magazyn and MG Orders.'],'wlasny'=>['Custom','You choose what it sees and which modules.']] as $v=>[$label,$help]){
            echo '<label class="mgoms-phones-tile"><input type="radio" name="'.esc_attr($n('wzor')).'" value="'.esc_attr($v).'"'.checked($wzor,$v,false).'> <strong>'.esc_html(self::x($label)).'</strong><span class="mgoms-muted">'.esc_html(self::x($help)).'</span></label>';
        }
        echo '</div><div class="mgoms-phones-custom">';
        foreach(['kwoty'=>'Amounts (sales, prices, order values)']+self::SCOPE_NAMES as $k=>$label)echo '<label class="mgoms-radio"><input type="checkbox" name="'.esc_attr($n($k)).'" value="1" data-scope="'.esc_attr($k).'"'.checked($s[$k],true,false).'> '.esc_html(self::x($label)).'</label>';
        echo '<p><strong>'.esc_html(self::x('Modules')).'</strong></p>';
        echo '<label class="mgoms-radio"><input type="radio" name="'.esc_attr($n('wszystkie')).'" value="1" data-all="1"'.checked($s['moduly']===null,true,false).'> '.esc_html(self::x('All modules, also those added later')).'</label>';
        echo '<label class="mgoms-radio"><input type="radio" name="'.esc_attr($n('wszystkie')).'" value="0" data-all="0"'.checked($s['moduly']!==null,true,false).'> '.esc_html(self::x('Only the selected modules')).' <span class="mgoms-muted">'.esc_html(self::x('A module added later stays hidden until you select it here.')).'</span></label><div class="mgoms-phones-modules">';
        foreach($modules as $id=>$m)echo '<label class="mgoms-radio"><input type="checkbox" name="'.esc_attr($n('moduly')).'[]" value="'.esc_attr((string)$id).'" data-module="'.esc_attr((string)$id).'"'.checked($s['moduly']===null||in_array((string)$id,$s['moduly'],true),true,false).'> '.esc_html((string)$m['name']).'</label>';
        echo '</div></div></fieldset>';
        echo '<p class="mgoms-option"><label><input type="checkbox" name="'.esc_attr($n('dane')).'" value="1"'.checked($s['dane_kupujacych'],true,false).'> <strong>'.esc_html(self::kx('Show buyer data to this phone',$kind)).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('Only the buyer\'s name and city, never e-mail, phone or address. Turn it on only for a phone of a person who handles orders (GDPR: minimum data). Notifications never contain buyer data.')).'</span></p></div></details>';
        // 1.6.7: „Dane do wysyłki” tylko dla komputera; w „Dodaj komputer” zaznacza się samo przy pakowaniu (skrypt), póki osoba sama go nie zmieni.
        if($kind==='komputer')echo '<p class="mgoms-option"><label><input type="checkbox" name="'.esc_attr($n('wysylka')).'" value="1" data-wysylka="'.($suffix===''?'auto':'1').'"'.checked(!empty($s['dane_wysylki']),true,false).'> <strong>'.esc_html(self::x('Shipping data for packing on this computer: delivery address, phone, buyer note and order notes')).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('The packer sees where and to whom the parcel goes. Selected by itself when you allow packing on a new computer; you can clear it. Off for existing computers until you select it. Only for computers, never for phones (GDPR: only for people who send parcels).')).'</span></p>';
        if($kind!=='komputer'){echo '<p class="mgoms-apps-note">'.esc_html(self::x('The phone app only views the store: it changes nothing, so there are no write rights here.')).'</p>';return;}
        $on=(int)!empty($s['zapis'])+(int)!empty($s['pakowanie']);
        echo '<details class="mgoms-grp is-write" open><summary><span aria-hidden="true">✎</span> '.esc_html(self::x('Write: what may be changed from this computer')).' <span class="mgoms-grp-n">'.esc_html(sprintf(self::x('on: %d'),$on)).'</span></summary><div class="mgoms-grp-body">';
        $stanowisko='<details class="mgoms-grp is-plain"'.(!empty($s['stanowisko'])?' open':'').'><summary><span aria-hidden="true">🖥</span> '.esc_html(self::x('Workstation and login')).'</summary><div class="mgoms-grp-body"><p class="mgoms-option"><label><input type="checkbox" name="'.esc_attr($n('stanowisko')).'" value="1"'.checked(!empty($s['stanowisko']),true,false).'> <strong>'.esc_html(self::x('Pinned to the workstation mode')).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('The app on this computer opens full screen for the warehouse; leaving it needs a login of an Administrator or a Manager. Off by default.')).'</span></p></div></details>';
        if($kind==='komputer')echo '<p class="mgoms-option"><label><input type="checkbox" name="'.esc_attr($n('zapis')).'" value="1"'.checked(!empty($s['zapis']),true,false).'> <strong>'.esc_html(self::x('Changes of store data from this computer')).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('Off by default. A logged-in employee changes only what the profile allows (orders, products, prices, offers, content) through the tasks of MG modules: always after a preview, logged and, where the module allows, with undo.')).'</span></p>';
        if($kind==='komputer')echo '<p class="mgoms-option"><label><input type="checkbox" name="'.esc_attr($n('pakowanie')).'" value="1" data-pakowanie="1"'.checked(!empty($s['pakowanie']),true,false).'> <strong>'.esc_html(self::x('Packing from this computer (start, stop and finish packing; the first change of store data from the app)')).'</strong></label><span class="mgoms-muted">'.esc_html(self::x('Off by default. Works only for a logged-in employee whose profile has the right "Packing" and only with MG Orders.')).'</span></p></div></details>'.$stanowisko; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $stanowisko: zbudowane wyżej z esc_html/esc_attr
    }
    private static function qr_svg($text,$px){
        if(!class_exists('MGOMS_Orders_Api_Qr',false)&&is_file(self::$dir.'/mobile-qr.php'))require_once self::$dir.'/mobile-qr.php';
        return class_exists('MGOMS_Orders_Api_Qr',false)?MGOMS_Orders_Api_Qr::svg($text,$px):'';
    }
    /**
     * Skrypt panelu (dołączony przez WordPress, stały tekst bez danych): wzory zakresu, spójność listy modułów z wyborem
     * „wszystkie / tylko zaznaczone”, odliczanie ważności kodu od chwili otwarcia strony (bez porównywania zegarów) i usunięcie
     * klucza ze strony po zamknięciu albo wygaśnięciu kodu. Serwer i tak bierze węższy wariant, gdy skrypt nie zadziała.
     */
    /**
     * 1.6.0 (właściciel 28.11.2026): samouczek „Pracownicy i aplikacje” w dymkach, jak w MG Importownik: przyciemnienie, podświetlony element,
     * dymek z krokiem X z 7, Wstecz / Dalej / Pomiń. Sam przełącza zakładki, niczego nie zapisuje w sklepie; startuje sam tylko raz
     * (znacznik w meta użytkownika przez admin-ajax z nonce). Kroki bez elementu na stronie (np. tylko dla administratora) są pomijane.
     */
    private static function tour(){
        if(!wp_script_is('mgoms-center','enqueued'))return;
        $steps=[
            ['','.mgoms-apps-tabs','Tabs and colors','Everything about the apps is here, in five tabs. Blue means reading (what the employee sees), red means writing (what the employee changes in the store).'],
            ['mgoms-pane-accounts','.mgoms-emp-addbtn','Add an employee','The wizard takes 5 short steps: who it is, profile, login, computers. At the end you get the password and a card to print.'],
            ['mgoms-pane-profiles','#mgoms-profiles','Profiles and rights','A profile decides what the employee sees and changes. Copy a ready profile to make your own with different rights.'],
            ['mgoms-pane-computers','#mgoms-pane-computers .mgoms-phones-add','Connect a computer','Add a computer and enter the one-time key in the MG OMS Desktop app. The key works for a short time and only once.'],
            ['mgoms-pane-computers','#mgoms-pane-computers .mgoms-phones-mine|#mgoms-pane-computers .mgoms-apps-part','Rights of a computer','Every computer has its own rights: blue bars are reading, red ones writing. An employee never gets more than the computer allows.'],
            ['mgoms-pane-phones','#mgoms-pane-phones .mgoms-phones-add|#mgoms-pane-phones .mgoms-apps-part','Phones','MG OMS Mobile only reads: sales, orders and stock on the phone. Connect it with a QR code.'],
            ['mgoms-pane-log','#mgoms-pane-log','Log and settings','Login rules, the work log and the activity of employees (off by default). Every change is recorded here.'],
        ];
        $out=[];
        foreach($steps as [$pane,$sel,$title,$text])$out[]=['p'=>$pane,'s'=>$sel,'t'=>self::x($title),'x'=>self::x($text)];
        $seen=(string)get_user_meta(get_current_user_id(),'mgoms_center_tour_apps',true)!=='';
        $cfg=['steps'=>$out,'auto'=>!$seen&&isset($_SERVER['REQUEST_METHOD'])&&sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))==='get','ajax'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('mgoms_center_tour'),
            'l'=>['step'=>self::x('Tutorial · step %1$d of %2$d'),'back'=>self::x('Back'),'next'=>self::x('Next'),'end'=>self::x('Finish'),'skip'=>self::x('Skip the tutorial')]];
        wp_add_inline_script('mgoms-center','(function(){var C='.wp_json_encode($cfg).';var go=document.querySelector("[data-mgoms-tour]");if(!go)return;
var ov,sp,bb,i=0,list=[];
function seen(){try{var d=new FormData();d.append("action","mgoms_center_tour");d.append("nonce",C.nonce);fetch(C.ajax,{method:"POST",body:d,credentials:"same-origin"});}catch(e){}}
function tab(p){if(!p)return;var a=document.querySelector(".mgoms-apps-tabs a[data-pane=\""+p+"\"]");if(a&&!a.classList.contains("is-on"))a.click();}
function target(s){if(!s.s)return null;var o=s.s.split("|");for(var k=0;k<o.length;k++){var e=document.querySelector(o[k]);if(e&&e.getClientRects().length)return e;}return null;}
function place(){var e=list[i]&&list[i].el;if(!e)return;var r=e.getBoundingClientRect(),m=6;sp.style.top=(r.top-m)+"px";sp.style.left=(r.left-m)+"px";sp.style.width=(r.width+2*m)+"px";sp.style.height=Math.min(r.height+2*m,window.innerHeight)+"px";
var w=Math.min(380,window.innerWidth-24),h=bb.offsetHeight,below=r.bottom+16+h<window.innerHeight,top=below?r.bottom+16:Math.max(12,r.top-16-h);if(!below&&r.top-16-h<12)top=Math.max(12,window.innerHeight-h-12);
var left=Math.max(12,Math.min(r.left,window.innerWidth-w-12));bb.style.width=w+"px";bb.style.top=top+"px";bb.style.left=left+"px";bb.classList.toggle("is-above",!below);bb.style.setProperty("--arrow",Math.max(16,Math.min(r.left+24-left,w-32))+"px");}
function show(n){i=n;var s=list[i];tab(s.p);s.el=target(s)||s.el;if(!s.el){return n<list.length-1?show(n+1):end();}
s.el.scrollIntoView({block:"center",behavior:"auto"});
bb.innerHTML="";var c=document.createElement("p");c.className="mgoms-tour-cnt";c.textContent=C.l.step.replace("%1$d",i+1).replace("%2$d",list.length);var h=document.createElement("h4");h.textContent=s.t;var x=document.createElement("p");x.textContent=s.x;
var row=document.createElement("div");row.className="mgoms-tour-row";function btn(t,cl,f){var b=document.createElement("button");b.type="button";b.className=cl;b.textContent=t;b.addEventListener("click",f);row.appendChild(b);return b;}
if(i>0)btn(C.l.back,"button",function(){show(i-1);});var nx=btn(i<list.length-1?C.l.next:C.l.end,"button button-primary",function(){i<list.length-1?show(i+1):end();});btn(C.l.skip,"button-link",end);
var d=document.createElement("span");d.className="mgoms-tour-dots";list.forEach(function(_,k){var q=document.createElement("i");if(k===i)q.className="is-on";d.appendChild(q);});row.appendChild(d);
bb.appendChild(c);bb.appendChild(h);bb.appendChild(x);bb.appendChild(row);place();nx.focus();}
function key(e){if(e.key==="Escape")end();else if(e.key==="ArrowRight"&&i<list.length-1)show(i+1);else if(e.key==="ArrowLeft"&&i>0)show(i-1);}
function end(){if(!ov)return;[ov,sp,bb].forEach(function(e){e.remove();});ov=null;window.removeEventListener("scroll",place,true);window.removeEventListener("resize",place);document.removeEventListener("keydown",key);seen();go.focus();}
function start(){if(ov)return;list=C.steps.map(function(s){return {p:s.p,s:s.s,t:s.t,x:s.x,el:null};}).filter(function(s){tab(s.p);return !!target(s);});tab((C.steps[0]||{}).p||"");if(!list.length)return;
ov=document.createElement("div");ov.className="mgoms-tour-dim";ov.addEventListener("click",end);sp=document.createElement("div");sp.className="mgoms-tour-spot";bb=document.createElement("div");bb.className="mgoms-tour";bb.setAttribute("role","dialog");bb.setAttribute("aria-live","polite");
document.body.appendChild(ov);document.body.appendChild(sp);document.body.appendChild(bb);window.addEventListener("scroll",place,true);window.addEventListener("resize",place);document.addEventListener("keydown",key);
var first=document.querySelector(".mgoms-apps-tabs a[data-pane]");if(first)first.click();show(0);}
go.addEventListener("click",start);if(C.auto)setTimeout(start,400);})();');
    }
    private static function panel_script(){
        if(!wp_script_is('mgoms-center','enqueued'))return;
        // 1.6.7: w formularzu „Dodaj komputer” zaznaczenie pakowania zaznacza też „Dane do wysyłki”, dopóki osoba sama nie zmieniła tego pola.
        wp_add_inline_script('mgoms-center','document.addEventListener("change",function(e){var t=e.target;if(!t||!t.matches)return;if(t.matches("[data-wysylka]")){t.setAttribute("data-wysylka","1");return;}if(t.matches("[data-pakowanie]")&&t.checked&&t.form){var w=t.form.querySelector("[data-wysylka=\\"auto\\"]");if(w)w.checked=true;}});');
        wp_add_inline_script('mgoms-center','(function(){var b=document.querySelector(".mgoms-apps-tabs");if(!b)return;var t=b.querySelectorAll("a[data-pane]");if(!t.length)return;
var M={"mgoms-phones":"mgoms-pane-phones","mgoms-computers":"mgoms-pane-computers","mgoms-accounts":"mgoms-pane-accounts","mgoms-profiles":"mgoms-pane-profiles","mgoms-accounts-settings":"mgoms-pane-log","mgoms-accounts-log":"mgoms-pane-log","mgoms-apps-log":"mgoms-pane-log","mgoms-wiz-done":"mgoms-pane-accounts"};
function show(id){var hit=false;t.forEach(function(a){var on=a.getAttribute("data-pane")===id;if(on)hit=true;a.classList.toggle("is-on",on);a.setAttribute("aria-selected",on?"true":"false");});if(!hit)return false;t.forEach(function(a){var p=document.getElementById(a.getAttribute("data-pane"));if(p)p.hidden=a.getAttribute("data-pane")!==id;});return true;}
var h=(location.hash||"").slice(1);if(!show(b.getAttribute("data-start")||"")&&!show(M[h]||h))show(t[0].getAttribute("data-pane"));
t.forEach(function(a){a.addEventListener("click",function(e){e.preventDefault();show(a.getAttribute("data-pane"));if(history.replaceState)history.replaceState(null,"","#"+a.getAttribute("data-pane"));});});window.addEventListener("hashchange",function(){var k=(location.hash||"").slice(1);show(M[k]||k);});})();');
        wp_add_inline_script('mgoms-center','(function(){
var W={pelny:{kwoty:1,statystyki:1,zamowienia:1,produkty:1,kompletacja:1,stan:1,all:1},magazyn:{kwoty:0,statystyki:0,zamowienia:1,produkty:1,kompletacja:1,stan:1,all:0,mods:["magazyn","zamowienia"]}};
document.querySelectorAll(".mgoms-phones-scope").forEach(function(f){
var lock=false;
function all(v){f.querySelectorAll("[data-all]").forEach(function(r){r.checked=(r.getAttribute("data-all")==="1")===v;});}
function apply(w){var t=W[w];if(!t)return;lock=true;f.querySelectorAll("[data-scope]").forEach(function(c){c.checked=!!t[c.getAttribute("data-scope")];});all(!!t.all);f.querySelectorAll("[data-module]").forEach(function(c){c.checked=!!t.all||(t.mods||[]).indexOf(c.getAttribute("data-module"))>-1;});lock=false;}
function mark(){var c=f.querySelector("input[value=wlasny]");f.classList.toggle("is-custom",!!(c&&c.checked));}
f.addEventListener("change",function(e){var el=e.target;if(el.name&&el.name.indexOf("mgoms_mobile_wzor")===0){apply(el.value);mark();return;}if(lock)return;
if(el.hasAttribute("data-all")&&el.getAttribute("data-all")==="1"&&el.checked)f.querySelectorAll("[data-module]").forEach(function(c){c.checked=true;});
if(el.hasAttribute("data-module")&&!el.checked)all(false);
var c=f.querySelector("input[value=wlasny]");if(c)c.checked=true;mark();});
});
document.querySelectorAll(".mgoms-phones-add form").forEach(function(f){f.addEventListener("submit",function(){var b=f.querySelector("button");if(b)setTimeout(function(){b.disabled=true;},0);});});
var n=document.querySelector(".mgoms-phones-new");
if(n){var end=Date.now()+parseInt(n.getAttribute("data-left"),10)*1000,t=n.querySelector(".mgoms-phones-timer"),done=false;
function hide(){if(done)return;done=true;n.querySelectorAll(".mgoms-phones-code,.mgoms-phones-manual").forEach(function(e){e.remove();});n.querySelectorAll("h4,p:not(.mgoms-phones-expired)").forEach(function(e){e.hidden=true;});n.querySelector(".mgoms-phones-expired").hidden=false;}
function tick(){if(done)return;var s=Math.max(0,Math.round((end-Date.now())/1000));t.textContent=Math.floor(s/60)+":"+("0"+s%60).slice(-2);if(s<=0){hide();return;}setTimeout(tick,1000);}
tick();n.querySelector(".mgoms-phones-close").addEventListener("click",hide);window.addEventListener("pagehide",hide);
if(window.history&&history.replaceState)history.replaceState(null,"",location.href);}
})();');
    }

    /* ===================== REST: rejestracja, klucz, zakres ===================== */

    /**
     * Trasy rejestrują się tylko dla żądania, które idzie dokładnie do tej przestrzeni (/mgoms-mobile/v1/…), i tylko gdy jest
     * aktywny telefon. Inne żądania REST sklepu (koszyk, kasa, panel) nic nie kosztują, punktu nie ma w indeksie /wp-json/,
     * a adres pisany inną wielkością liter po prostu nie istnieje.
     */
    public static function routes(){
        if(!MGOMS_Center::mobile_request())return;
        $active=self::any_active();
        // Bez działającego telefonu punkt jest samą bramką: dla telefonów chwilowo wyłączonych (403 „wylaczony”, aplikacja czeka)
        // i przez 30 dni po odebraniu dostępu (401 „klucz”, aplikacja usuwa sklep, plan 2.1). Poza tym punktu nie ma (404).
        if(!$active&&!self::any_disabled()&&!MGOMS_Center::mobile_revoked())return;
        // Odpowiedzi tej przestrzeni to zawsze zwykły JSON z prawdziwym kodem HTTP: bez koperty, JSONP i nadpisywania metody.
        unset($_GET['_envelope'],$_GET['_jsonp'],$_GET['_method'],$_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- parametry są usuwane, nie czytane
        add_filter('rest_pre_dispatch',[__CLASS__,'gate'],1,3);
        add_filter('rest_pre_serve_request',[__CLASS__,'headers'],11,4);
        if(!$active)return;
        $map=['/info'=>'info','/pulpit'=>'pulpit','/karta/(?P<id>[a-z0-9_-]{1,40})'=>'karta','/zamowienia'=>'zamowienia','/zamowienia/stany'=>'zamowienia_stany','/zamowienie/(?P<id>\d{1,12})'=>'zamowienie',
            '/dziennik/(?P<id>[a-z0-9_-]{1,40})'=>'dziennik','/zdarzenia'=>'zdarzenia','/zdarzenia/rodzaje'=>'rodzaje','/stan'=>'stan','/statystyki'=>'statystyki',
            '/szukaj'=>'szukaj','/produkt'=>'produkty_ean','/produkt/(?P<id>\d{1,12})'=>'produkt','/kompletacja'=>'kompletacja'];
        foreach($map as $route=>$method){
            register_rest_route(self::NS,$route,['methods'=>'GET','callback'=>static fn($req)=>self::handle($method,$req),'permission_callback'=>[__CLASS__,'permission'],'show_in_index'=>false]);
        }
        // 1.4.0: trasy aplikacji na komputer (desktop.php), gdy ta część łącznika jest w kopii.
        if(MGOMS_Center::desktop())MGOMS_Orders_Api_Desktop::routes();
    }
    /**
     * Bramka całej przestrzeni, przed dopasowaniem trasy: bez ważnego klucza zawsze 401 (także nieznana trasa, OPTIONS, inne
     * metody i błędne ciało żądania), więc bez klucza nie da się niczego wybadać. Z kluczem istnieje tylko GET (i HEAD).
     */
    public static function gate($result,$server,$request){
        if(!self::ours($request))return $result;
        $p=self::permission($request);
        if($p!==true){
            $code=is_wp_error($p)?$p->get_error_code():'';
            if($code==='mgoms_mobile_limit')return self::limited();
            if($code==='mgoms_mobile_wylaczony')return new WP_REST_Response(['api'=>self::API,'kod'=>'wylaczony'],403);
            return new WP_REST_Response(['api'=>self::API,'kod'=>'klucz'],401);
        }
        // Trasy są pisane małymi literami: inna wielkość liter i sam korzeń przestrzeni nie istnieją (WordPress dopasowałby je mimo to).
        $route=(string)$request->get_route();
        if(strpos($route.'/','/'.self::NS.'/')!==0||$route!==strtolower($route)||rtrim($route,'/')==='/'.self::NS||!preg_match('#^/[a-z0-9/_.-]+\z#',$route))return self::none(); // 1.6.10: trasa to wyłącznie małe litery, cyfry i znaki / _ . - (jedno, ścisłe sprawdzenie dla wszystkich tras)
        // 1.4.0: trasy aplikacji na komputer (konta, logowanie, pakowanie, ekrany startowe; desktop.php): tylko komputer, także POST.
        $desk=class_exists('MGOMS_Orders_Api_Desktop',false);
        if($desk&&MGOMS_Orders_Api_Desktop::is_route($request)){
            if(!self::throttle(self::$device,'r',self::RATE))return self::limited();
            return MGOMS_Orders_Api_Desktop::gate($request,self::$device)??$result;
        }
        if(!in_array($request->get_method(),['GET','HEAD'],true))return self::none();
        if(!self::throttle(self::$device,'r',self::RATE))return self::limited();
        // Komputer z sesją pracownika (albo bez niej, gdy sklep wymaga logowania): desktop.php decyduje przed trasą.
        if($desk&&($r=MGOMS_Orders_Api_Desktop::old_gate($request,self::$device)))return $r;
        return $result;
    }
    /** Żądanie do tej przestrzeni (także jej korzeń i adres pisany inną wielkością liter, bo WordPress dopasowuje trasy bez rozróżniania liter). */
    private static function ours($request){
        return $request instanceof WP_REST_Request&&(bool)preg_match('#^/'.preg_quote(self::NS,'#').'(?![a-z0-9_.-])#i',(string)$request->get_route()); // 1.6.10: wszystko, co zaczyna się od przestrzeni i nie jest inną nazwą
    }
    /**
     * Klucz z nagłówka X-MGOMS-Key. Poprawny klucz zawsze przechodzi. Limit prób dotyczy jedynego przypadku, w którym zgadywanie
     * ma sens: istniejący telefon i zły sekret (10 błędów w minutę, potem 429 dla kolejnych błędnych prób przez 10 minut;
     * licznik na telefon, więc najwyżej 50 liczników). Brak nagłówka, zły format i nieznany telefon to zwykłe 401 bez zapisu.
     */
    public static function permission($req){
        // WordPress woła to sprawdzenie ponownie (bramka, trasa, nagłówek Allow): ta sama odpowiedź, bez drugiego liczenia próby.
        $header=(string)$req->get_header('x_mgoms_key');
        if(self::$checked!==null&&self::$checked[0]===$header)return self::$checked[1];
        self::$device=null;
        [$d,$guessed,$off]=self::authenticate($header);
        if($d){
            self::$device=$d;
            return (self::$checked=[$header,true])[1];
        }
        if($off)return (self::$checked=[$header,new WP_Error('mgoms_mobile_wylaczony','Phone disabled for now.',['status'=>403])])[1];
        $limit=false;
        if($guessed!==''){
            if(get_transient('mgoms_mob_b_'.$guessed))$limit=true;
            else{
                $n=(int)get_transient('mgoms_mob_f_'.$guessed)+1;
                set_transient('mgoms_mob_f_'.$guessed,$n,MINUTE_IN_SECONDS);
                if($n>=10)set_transient('mgoms_mob_b_'.$guessed,1,10*MINUTE_IN_SECONDS);
            }
        }
        return (self::$checked=[$header,$limit?new WP_Error('mgoms_mobile_limit','Too many attempts.',['status'=>429]):new WP_Error('mgoms_mobile_klucz','Invalid or revoked key.',['status'=>401])])[1];
    }
    /**
     * Zwraca [telefon albo null, identyfikator istniejącego telefonu, dla którego podano zły sekret (inaczej ''), czy telefon jest
     * chwilowo wyłączony]. Wyłączony telefon (dobry klucz, stan z REVERSIBLE) nie jest „widziany”, więc po 90 dniach od ostatniego
     * udanego zapytania wygasa jak każdy nieużywany i od tej pory dostaje 401 „klucz”.
     */
    private static function authenticate($key){
        if(!preg_match('/^mgm1_([a-f0-9]{12})_([A-Za-z0-9_-]{43})\z/',$key,$m))return [null,'',false];
        $devices=self::devices();
        $d=$devices[$m[1]]??null;
        $hash=hash('sha256',$m[2]);
        if(!is_array($d))return [null,'',false];
        if(!hash_equals((string)($d['hash']??''),$hash))return [null,$m[1],false];
        $p=self::problem($d);
        if($p!=='')return [null,'',in_array($p,self::REVERSIBLE,true)];
        // Pierwsze użycie i „ostatnio widziany” najwyżej raz na godzinę: jedyny zapis API, tylko we własnej opcji łącznika.
        $now=time();
        if(empty($d['uzyty'])||$now-(int)$d['widziany']>=HOUR_IN_SECONDS){
            $app=preg_match('#MG-OMS-Mobile/([0-9A-Za-z.\-]{1,20})#',isset($_SERVER['HTTP_USER_AGENT'])?sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])):'',$v)?$v[1]:'';
            if(empty($d['uzyty']))$d['uzyty']=$now;
            $d['widziany']=$now;
            if($app!=='')$d['aplikacja']=$app;
            self::touch($m[1],$d,$now);
        }
        return [$d,'',false];
    }
    /**
     * Zapis „ostatnio widziany” w osobnej opcji (API nigdy nie zapisuje listy telefonów, więc nie przywróci odebranego dostępu):
     * warunkowo, na świeżym odczycie, żeby dwa telefony naraz nie gubiły sobie wpisów. Nieudany zapis ponowi następne żądanie.
     */
    private static function touch($id,$d,$now){
        for($try=0;$try<3;$try++){
            $raw=self::raw(self::OPT_SEEN);
            $seen=self::unpack($raw);
            $first=(int)($seen[$id]['uzyty']??0);
            $seen[$id]=['uzyty'=>$first?:(int)$d['uzyty'],'widziany'=>$now,'aplikacja'=>(string)($d['aplikacja']??'')];
            if(self::swap(self::OPT_SEEN,$raw,$seen))break;
        }
        // Znacznik „aktywne do” przesuwamy najwyżej raz na dobę (to opcja wczytywana na start).
        $until=$now+self::IDLE;
        if($until-(int)get_option(MGOMS_Center::OPT_MOBILE_ON,0)>DAY_IN_SECONDS)update_option(MGOMS_Center::OPT_MOBILE_ON,(string)$until,true);
    }
    /**
     * Nagłówki każdej odpowiedzi tej przestrzeni (także błędów), wysyłane wprost tuż przed treścią, czyli także po „kopercie”:
     * bez pamięci podręcznej po drodze (sygnały wysyła też MGOMS_Center::mobile_nocache() na starcie żądania) i bez CORS.
     */
    public static function headers($served,$result,$request,$server){
        if(!self::ours($request)||headers_sent())return $served;
        foreach(['Access-Control-Allow-Origin','Access-Control-Allow-Methods','Access-Control-Allow-Credentials','Access-Control-Allow-Headers','Access-Control-Expose-Headers'] as $h)header_remove($h);
        MGOMS_Center::mobile_nocache_headers();
        return $served;
    }
    /**
     * Telefon nie widzi więcej niż konto, które go dodało: zamówienia, produkty i raporty wymagają tych samych uprawnień,
     * którymi WooCommerce chroni je w panelu (standardowy kierownik sklepu i administrator mają wszystkie).
     */
    public static function effective($s,$user){
        if(!user_can($user,'edit_shop_orders')){$s['zamowienia']=false;$s['kompletacja']=false;$s['dane_wysylki']=false;}
        if(!user_can($user,'edit_products'))$s['produkty']=false;
        if(!user_can($user,'view_woocommerce_reports'))$s['statystyki']=false;
        return $s;
    }
    /** Wspólna obsługa trasy: użytkownik = osoba, która dodała telefon (telefon widzi tyle co ona), język z Accept-Language. */
    private static function handle($method,$req){
        $d=self::$device;
        if(!$d)return new WP_Error('mgoms_mobile_klucz','Invalid or revoked key.',['status'=>401]);
        self::$lang=self::request_lang($req);
        self::$started=microtime(true);
        $prev=get_current_user_id();
        wp_set_current_user((int)$d['user']);
        $switched=function_exists('switch_to_locale')&&self::LOCALES[self::$lang]!==get_locale()?switch_to_locale(self::LOCALES[self::$lang]):false;
        try{
            $s=self::effective(self::scope($d),(int)$d['user']);
            // 1.4.0: zalogowany pracownik na komputerze widzi zakres komputera ograniczony prawami swojego profilu.
            if(self::kind($d)==='komputer'&&class_exists('MGOMS_Orders_Api_Desktop',false))$s=MGOMS_Orders_Api_Desktop::narrow($s,$method);
            $out=$s instanceof WP_REST_Response?$s:self::$method($req,$s,$d);
        }catch(Throwable $e){
            if(defined('WP_DEBUG')&&WP_DEBUG&&function_exists('error_log'))error_log('MG OMS Mobile: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG
            $out=new WP_REST_Response(['api'=>self::API,'kod'=>'blad'],500);
        }finally{
            wp_set_current_user($prev);
            if($switched)restore_previous_locale();
            self::$lang=null;
        }
        if($out instanceof WP_REST_Response||$out instanceof WP_Error)return $out;
        return new WP_REST_Response($out,200);
    }
    private static function deny(){ return new WP_REST_Response(['api'=>self::API,'kod'=>'poza_zakresem'],403); }
    private static function none(){ return new WP_REST_Response(['api'=>self::API,'kod'=>'nie_ma'],404); }
    private static function bad(){ return new WP_REST_Response(['api'=>self::API,'kod'=>'zle_parametry'],400); }
    private static function limited(){ return new WP_REST_Response(['api'=>self::API,'kod'=>'limit'],429); }
    public static function visible($s,$id){ return $s['moduly']===null||in_array((string)$id,$s['moduly'],true); }
    public static function wc(){ return function_exists('wc_get_orders')&&function_exists('wc_get_order'); }
    /** Parametr zapytania jako tekst: null, gdy go nie ma; false, gdy to nie tekst (np. tablica), co trasa zamienia na 400. */
    public static function param($req,$name){
        $q=$req->get_query_params();
        if(!is_array($q)||!isset($q[$name]))return null;
        return is_scalar($q[$name])?(string)$q[$name]:false;
    }
    /** Identyfikator z adresu trasy (nie z parametrów zapytania ani ciała, które mogłyby go podmienić). */
    public static function url_id($req){
        $u=$req->get_url_params();
        return is_array($u)&&is_scalar($u['id']??null)?(string)$u['id']:'';
    }
    /** Budżet czasu na funkcje modułów w jednej odpowiedzi: po 5 sekundach kolejne moduły są pomijane (wolny moduł nie zawiesi telefonu). */
    private static function in_time(){
        return self::$started===null||microtime(true)-self::$started<5;
    }

    /** Kwota {tekst, grosze, waluta} albo null, gdy telefon nie ma prawa do kwot. $cur (1.6.5): waluta zamówienia (np. EUR z Allegro); pusta = waluta sklepu. */
    public static function amount($value,$s,$cur=''){
        if(!$s['kwoty']||$value===null||$value==='')return null;
        $value=(float)$value;
        $cur=is_string($cur)&&preg_match('/^[A-Z]{3}\z/',$cur)?$cur:(function_exists('get_woocommerce_currency')?(string)get_woocommerce_currency():'');
        $text=function_exists('wc_price')?html_entity_decode(wp_strip_all_tags((string)wc_price($value,['currency'=>$cur])),ENT_QUOTES,'UTF-8'):number_format_i18n($value,2).' '.$cur;
        return ['tekst'=>trim($text),'grosze'=>(int)round($value*100),'waluta'=>$cur];
    }
    private static function call($cb,...$args){
        if(!self::in_time())return null;
        try{return call_user_func_array($cb,$args);}catch(Throwable $e){return null;}
    }
    /** Osoba, która dodała telefon, ma uprawnienie do modułu (to samo, którym panel chroni stronę modułu). W trasie bieżącym użytkownikiem jest ta osoba. */
    private static function module_allowed($m){
        return empty($m['capability'])||!is_string($m['capability'])||current_user_can($m['capability']);
    }
    /** Funkcja `mobile.<klucz>` modułu albo null (brak, nie do wywołania, brak uprawnienia do modułu). */
    private static function mobile_cb($m,$key){
        if(!is_array($m['mobile']??null)||!self::module_allowed($m))return null;
        $cb=$m['mobile'][$key]??null;
        return is_callable($cb)?$cb:null;
    }
    /**
     * Sekcje z danych modułu: najwyżej 10 sekcji po 20 wierszy, bez HTML. Wiersz z danymi osobowymi ('osobowe' => true) bez zgody
     * telefonu wychodzi jako „Kupujący ukryty” bez wartości i bez linku. Bez prawa do kwot wartość tylko z wiersza 'kwota' => false.
     */
    public static function sections($raw,$s){
        $raw=is_array($raw)&&isset($raw['sekcje'])?$raw['sekcje']:$raw;
        $out=[];
        foreach(array_slice(is_array($raw)?$raw:[],0,10) as $sec){
            if(!is_array($sec))continue;
            $rows=[];
            foreach(array_slice((array)($sec['wiersze']??[]),0,20) as $r){
                if(!is_array($r))continue;
                $safe=self::safe($r);
                // Znacznik `osobowe` jako klucz; logiczne true na pozycji linku albo za nim też znaczy „dane osobowe” (starszy zapis planu).
                $hide=!$s['dane_kupujacych']&&(!empty($r['osobowe'])||($r[3]??null)===true||($r[4]??null)===true);
                $value=$r[1]??($r['wartosc']??'');
                $row=['tekst'=>$hide?self::x('Buyer hidden'):self::label($r[0]??($r['tekst']??''),200,$safe,$s),
                    'wartosc'=>(!$hide&&($s['kwoty']||$safe))?self::mtxt($value,80):null,'warn'=>!empty($r[2]??($r['warn']??false))];
                $link=$hide?'':self::link($r[3]??($r['link']??''));
                if($link!=='')$row['link']=$link;
                $rows[]=$row;
            }
            $out[]=['tytul'=>self::label($sec['tytul']??'',120,self::safe($sec),$s),'wiersze'=>$rows];
        }
        return $out;
    }

    /* ===================== Trasy ===================== */

    private static function info($req,$s,$d){
        return ['api'=>self::API,'sklep'=>self::txt(get_bloginfo('name'),120),'adres'=>home_url('/'),'waluta'=>function_exists('get_woocommerce_currency')?(string)get_woocommerce_currency():'',
            'strefa'=>wp_timezone_string(),'lacznik'=>MGOMS_Center::VERSION,'dostawca'=>'mg-orders','dostawca_wersja'=>defined('MGOMS_ORDERS_VERSION')?(string)MGOMS_ORDERS_VERSION:'','umowa'=>self::CONTRACT,'telefon'=>(string)$d['nazwa'],'rodzaj'=>self::kind($d),'dane_kupujacych'=>$s['dane_kupujacych'],'zakres'=>$s]
            +(self::kind($d)==='komputer'&&class_exists('MGOMS_Orders_Api_Desktop',false)?MGOMS_Orders_Api_Desktop::info_fields($d):[]);
    }
    /** Nowa wersja modułu tylko z tego, co sklep już ma: lista wersji pulpitu (gdy właściciel ją włączył) i informacja WordPressa o aktualizacjach. */
    private static function newer($id,$version){
        $folder=(string)(MGOMS_Center::CATALOG[$id]['folder']??'');
        if($folder===''||!preg_match('/^\d/',(string)$version))return '';
        $best='';
        if(get_option(MGOMS_Center::OPT_UPDATES,'')==='yes'){
            $cache=get_transient(MGOMS_Center::CACHE_VERSIONS);
            foreach((array)(is_array($cache)?($cache[$folder]??[]):[]) as $v)if(is_string($v)&&($best===''||version_compare($v,$best,'>')))$best=$v;
        }
        $updates=get_site_transient('update_plugins');
        if(is_object($updates)&&!empty($updates->response))foreach((array)$updates->response as $file=>$u){
            if(strtok((string)$file,'/')===$folder&&is_object($u)&&!empty($u->new_version)&&($best===''||version_compare((string)$u->new_version,$best,'>')))$best=(string)$u->new_version;
        }
        return ($best!==''&&version_compare($best,(string)$version,'>'))?$best:'';
    }
    /**
     * Krótka pamięć podręczna surowych danych (przed nałożeniem zakresu telefonu, więc telefony o różnych zakresach nie widzą
     * cudzego wyniku). Klucze są stałe (osoba, język, moduł), więc nie zostawiają śmieci w wp_options.
     */
    private static function cached($key,$ttl,$fn){
        $c=get_transient($key);
        if(is_array($c)&&array_key_exists('v',$c))return $c['v'];
        $v=$fn();
        set_transient($key,['v'=>$v],$ttl);
        return $v;
    }
    /** Karty modułów tej osoby (te same kafelki co pulpit), pamiętane 60 s; zakres telefonu nakładany potem. */
    private static function cards_raw(){
        return self::cached('mgoms_mob_p_'.md5(get_current_user_id().'|'.self::$lang.'|'.MGOMS_Center::VERSION),MINUTE_IN_SECONDS,static function(){
            $c=[];
            foreach(self::modules(true,'dash') as $id=>$m){
                $t=MGOMS_Center::tile($m);
                $c[(string)$id]=['id'=>(string)$id,'nazwa'=>self::txt(preg_replace('/^MG\s+/u','',(string)$m['name']),60),'wersja'=>self::txt($m['version']??'',20),'kolor'=>MGOMS_Center::color((string)$id),
                    'status'=>$t['status'],'text'=>self::txt($t['text'],2000),'safe'=>!empty($t['safe']),'facts'=>$t['facts'],'link'=>self::link($t['link']),'szczegoly'=>self::mobile_cb($m,'karta')!==null,'nowa_wersja'=>self::newer((string)$id,(string)($m['version']??''))];
            }
            return $c;
        });
    }
    /**
     * Karta dla telefonu. Bez prawa do kwot: wartość faktu tylko oznaczona ('kwota' => false), a opis kafelka tylko wtedy,
     * gdy moduł oznaczył cały kafelek ('kwota' => false); inaczej opis jest pusty (domyślnie zakaz, bez zgadywania wyrażeniem).
     */
    private static function card($c,$s){
        $facts=[];
        foreach($c['facts'] as $f){
            $safe=!empty($f[3]);
            $facts[]=[self::label($f[0],60,$safe,$s),($s['kwoty']||$safe)?self::mtxt($f[1],40):null,!empty($f[2])];
        }
        $c['facts']=$facts;
        $c['text']=($s['kwoty']||!empty($c['safe']))?self::mtxt($c['text'],300):'';
        unset($c['safe']);
        if($c['nowa_wersja']==='')unset($c['nowa_wersja']);
        return $c;
    }
    /** Liczby „Dziś” wspólne dla wszystkich telefonów, pamiętane 60 s (kwotę zakrywa zakres telefonu przy odpowiedzi). */
    private static function today(){
        $day=wp_date('Y-m-d');
        $c=get_transient('mgoms_mob_d');
        if(is_array($c)&&($c['d']??'')===$day)return $c;
        [$from,$to]=self::range('dzis');
        $sum=self::sum_statuses(self::aggregate($from,$to),self::sales());
        $c=['d'=>$day,'n'=>$sum[0],'s'=>$sum[1],'p'=>self::count_processing()];
        set_transient('mgoms_mob_d',$c,MINUTE_IN_SECONDS);
        return $c;
    }
    /** „Do wysłania”: zamówienia w realizacji, jedno zapytanie po indeksie (typ, stan). */
    private static function count_processing(){
        global $wpdb;
        if(self::hpos())return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE type='shop_order' AND status='wc-processing'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela zamówień WooCommerce (HPOS), bez danych z wejścia
        return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='shop_order' AND post_status='wc-processing'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- licznik zamówień w realizacji, bez danych z wejścia
    }
    private static function pulpit($req,$s){
        $cards=[];
        $attention=0;
        foreach(self::cards_raw() as $id=>$c){
            if(!self::visible($s,$id))continue;
            $cards[]=self::card($c,$s);
            if($c['status']==='warning'||$c['status']==='error')$attention++;
        }
        $statuses=array_column($cards,'status');
        $status=in_array('error',$statuses,true)?'error':(in_array('warning',$statuses,true)?'warning':(in_array('ok',$statuses,true)?'ok':'idle'));
        $today=['zamowienia'=>null,'sprzedaz'=>null,'do_wyslania'=>null,'do_uwagi'=>$attention];
        if(self::wc()&&($s['zamowienia']||$s['statystyki'])){
            $t=self::today();
            $today['zamowienia']=(int)$t['n'];
            $today['sprzedaz']=self::amount($t['s'],$s);
            $today['do_wyslania']=(int)$t['p'];
        }
        return ['api'=>self::API,'sklep'=>self::txt(get_bloginfo('name'),120),'czas'=>wp_date(DATE_ATOM),'stan'=>['status'=>$status,'text'=>self::attention_text($attention)],'dzis'=>$today,'karty'=>$cards];
    }
    /** Surowe sekcje modułu przycięte do limitów i do prostych wartości (nadają się do pamięci podręcznej). */
    private static function raw_sections($raw){
        $raw=is_array($raw)&&isset($raw['sekcje'])?$raw['sekcje']:$raw;
        $out=[];
        foreach(array_slice(is_array($raw)?$raw:[],0,10) as $sec){
            if(!is_array($sec))continue;
            $rows=[];
            foreach(array_slice((array)($sec['wiersze']??[]),0,20) as $r)if(is_array($r))$rows[]=array_filter($r,static fn($v)=>is_scalar($v)||$v===null);
            $o=['tytul'=>is_scalar($sec['tytul']??null)?(string)$sec['tytul']:'','wiersze'=>$rows];
            if(self::safe($sec))$o['kwota']=false;
            $out[]=$o;
        }
        return $out;
    }
    private static function karta($req,$s){
        $id=self::url_id($req);
        $mods=self::modules(true,'dash');
        if($id===''||!isset($mods[$id]))return self::none();
        if(!self::visible($s,$id))return self::deny();
        $raw=self::cards_raw();
        if(!isset($raw[$id]))return self::none();
        $cb=self::mobile_cb($mods[$id],'karta');
        $sections=$cb?self::cached('mgoms_mob_k_'.md5(get_current_user_id().'|'.self::$lang.'|'.$id),MINUTE_IN_SECONDS,static fn()=>self::raw_sections(self::call($cb))):[];
        return ['api'=>self::API,'karta'=>self::card($raw[$id],$s),'sekcje'=>self::sections($sections,$s)];
    }
    private static function dziennik($req,$s){
        $id=self::url_id($req);
        if($id==='center'){
            $file=MGOMS_Center::dir().'/changelog.php';
            $log=is_file($file)?include $file:[];
            $out=[];
            foreach(array_slice(is_array($log)?$log:[],0,30,true) as $v=>$e)$out[]=['wersja'=>(string)$v,'data'=>(string)($e[0]??''),'zmiany'=>array_map(fn($i)=>self::txt(self::$lang==='pl'?($i[1]??''):($i[0]??''),500),(array)($e[1]??[]))];
            return ['api'=>self::API,'modul'=>'center','zainstalowana'=>MGOMS_Center::VERSION,'wersje'=>$out];
        }
        $mods=self::modules();
        if($id===''||!isset($mods[$id]))return self::none();
        if(!self::visible($s,$id))return self::deny();
        $cb=self::mobile_cb($mods[$id],'dziennik');
        if(!$cb)return self::none();
        $out=[];
        foreach(array_slice((array)self::call($cb),0,30) as $v){
            if(!is_array($v)||empty($v['wersja']))continue;
            $out[]=['wersja'=>self::txt($v['wersja'],20),'data'=>self::txt($v['data']??'',10),'zmiany'=>array_values(array_map(fn($i)=>self::mtxt($i,500),array_slice(array_filter((array)($v['zmiany']??[]),'is_scalar'),0,50)))];
        }
        $res=['api'=>self::API,'modul'=>$id,'zainstalowana'=>self::txt($mods[$id]['version']??'',20),'wersje'=>$out];
        $new=self::newer($id,(string)($mods[$id]['version']??''));
        if($new!=='')$res['nowa']=['wersja'=>$new,'data'=>'','zmiany'=>[]];
        return $res;
    }

    /* ----- Zamówienia: liczby z jednej zbiorczej kwerendy (HPOS albo wpisy), listy przez wc_get_orders ----- */

    private static function sales(){
        $st=apply_filters('mgoms_center_mobile_sales_statuses',self::SALES);
        return array_values(array_filter(is_array($st)?$st:self::SALES,'is_string'));
    }
    public static function hpos(){
        return class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')&&\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }
    /** Stany zamówień sklepu (bez wc-), bez szkiców kasy. */
    public static function statuses(){
        $out=[];
        foreach(function_exists('wc_get_order_statuses')?wc_get_order_statuses():[] as $k=>$name){
            $k=preg_replace('/^wc-/','',(string)$k);
            if($k!=='checkout-draft')$out[$k]=self::txt($name,60);
        }
        return $out;
    }
    /**
     * Kolory i grupy stanów zamówień (1.3.1) z modułu, który zgłasza `mobile.statusy` (MG Zamówienia); łącznik nie czyta jego opcji sam
     * (zasada 8). To wygląd stanów WooCommerce, nie dane modułu, więc dotyczy każdego telefonu z prawem do zamówień (uprawnienie modułu
     * `capability` obowiązuje). Bez takiego modułu albo przy błędzie: ['grupy' => [], 'statusy' => []].
     *   'statusy' => callable(): ['grupy' => [['id' => …, 'nazwa' => …], …], 'statusy' => [slug bez wc- => ['kolor' => '#rrggbb', 'grupa' => id], …]]
     */
    private static function status_info(){
        if(self::$status_info!==null)return self::$status_info;
        $out=['grupy'=>[],'statusy'=>[]];
        foreach(self::modules() as $m){
            $cb=is_array($m['mobile']??null)&&self::module_allowed($m)&&is_callable($m['mobile']['statusy']??null)?$m['mobile']['statusy']:null;
            if(!$cb)continue;
            $raw=self::call($cb);
            if(!is_array($raw))break;
            foreach(array_slice(is_array($raw['grupy']??null)?$raw['grupy']:[],0,30) as $g){
                $id=is_array($g)&&is_string($g['id']??null)?$g['id']:'';
                $name=is_array($g)?self::txt($g['nazwa']??'',60):'';
                if(preg_match('/^[a-z0-9_-]{1,40}\z/',$id)&&$name!==''&&!isset($out['grupy'][$id]))$out['grupy'][$id]=$name;
            }
            foreach(array_slice(is_array($raw['statusy']??null)?$raw['statusy']:[],0,200,true) as $slug=>$v){
                $slug=preg_replace('/^wc-/','',(string)$slug);
                if(!preg_match('/^[a-z0-9_-]{1,40}\z/',$slug)||!is_array($v))continue;
                $color=is_string($v['kolor']??null)&&preg_match('/^#[0-9a-fA-F]{6}\z/',$v['kolor'])?strtolower($v['kolor']):null;
                $group=is_string($v['grupa']??null)&&isset($out['grupy'][$v['grupa']])?$v['grupa']:null;
                $out['statusy'][$slug]=['kolor'=>$color,'grupa'=>$group];
            }
            break;
        }
        return self::$status_info=$out;
    }
    /** Granice okresu w strefie czasowej sklepu: [od, do) jako znaczniki czasu. */
    private static function range($zakres,$days_back=0){
        $now=new DateTimeImmutable('now',wp_timezone());
        $mid=$now->setTime(0,0);
        if($zakres==='wczoraj')return [$mid->modify('-1 day')->getTimestamp(),$mid->getTimestamp()];
        if($zakres==='7dni')return [$mid->modify('-6 days')->getTimestamp(),$now->getTimestamp()+1];
        if($zakres==='dzien'){$a=$mid->modify('-'.(int)$days_back.' days');return [$a->getTimestamp(),$a->modify('+1 day')->getTimestamp()];}
        if($zakres==='wszystkie')return [0,$now->getTimestamp()+1]; // 1.6.4: wszystkie zamówienia, bez zakresu dat
        return [$mid->getTimestamp(),$now->getTimestamp()+1];
    }
    /**
     * Liczba i suma zamówień w okresie według stanu: [stan => [ile, suma]] (albo według kwadransów dla statystyk). Jedna kwerenda.
     * HPOS: indeks po dacie GMT. Stary zapis (wpisy): jedyny indeks to (typ, stan, data lokalna), więc zawężamy listą stanów
     * i datą lokalną z zapasem doby, a dokładne granice daje data GMT; bez tego każde zapytanie czytałoby wszystkie zamówienia.
     */
    /** Liczba i suma zamówień w zakresie dat: według stanów albo (bucket) w kwadransach sprzedaży. $kanal (1.3.0): tylko zamówienia tego kanału ('sklep' = bez kanału). */
    private static function aggregate($from,$to,$bucket=false,$kanal=''){
        global $wpdb;
        $a=gmdate('Y-m-d H:i:s',(int)$from);
        $b=gmdate('Y-m-d H:i:s',(int)$to);
        $sales=array_map(static fn($x)=>'wc-'.$x,self::sales());
        if($bucket&&!$sales)return [];
        $hpos=self::hpos();
        $w=['1=1',[]];
        if($kanal!==''&&!$bucket){
            $w=MGOMS_Center::channels_ready()?MGOMS_Center_Channels::order_where($kanal,$hpos,$hpos?'o.id':'p.ID'):null;
            if(!$w)return [];
        }
        if($hpos){
            if($bucket){
                $in=implode(',',array_fill(0,count($sales),'%s'));
                $rows=$wpdb->get_results($wpdb->prepare("SELECT TIMESTAMPDIFF(MINUTE,'1970-01-01 00:00:00',date_created_gmt) DIV 15 AS k, COUNT(*) AS n, SUM(total_amount) AS s FROM {$wpdb->prefix}wc_orders WHERE type='shop_order' AND date_created_gmt>=%s AND date_created_gmt<%s AND status IN ({$in}) GROUP BY k",array_merge([$a,$b],$sales)),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- tabela HPOS z prefiksu bazy; {$in} to same %s (liczba stanów); wartości przez prepare
            }else{
                $rows=$wpdb->get_results($wpdb->prepare("SELECT o.status AS k, COUNT(*) AS n, SUM(o.total_amount) AS s FROM {$wpdb->prefix}wc_orders o WHERE o.type='shop_order' AND o.date_created_gmt>=%s AND o.date_created_gmt<%s AND {$w[0]} GROUP BY o.status",array_merge([$a,$b],$w[1])),ARRAY_A); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- tabela HPOS z prefiksu bazy; {$w[0]} to warunek kanału ze stałych łącznika i znaczników %s (MGOMS_Center_Channels::order_where, bez danych wejściowych); wartości przez prepare
            }
        }else{
            $la=wp_date('Y-m-d H:i:s',(int)$from-DAY_IN_SECONDS);
            $lb=wp_date('Y-m-d H:i:s',(int)$to+DAY_IN_SECONDS);
            $st=$bucket?$sales:array_values(array_unique(array_merge(array_map('strval',array_keys(function_exists('wc_get_order_statuses')?wc_get_order_statuses():[])),$sales)));
            if(!$st)return [];
            $in=implode(',',array_fill(0,count($st),'%s'));
            if($bucket){
                $rows=$wpdb->get_results($wpdb->prepare("SELECT TIMESTAMPDIFF(MINUTE,'1970-01-01 00:00:00',p.post_date_gmt) DIV 15 AS k, COUNT(*) AS n, SUM(CAST(m.meta_value AS DECIMAL(20,4))) AS s FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_order_total' WHERE p.post_type='shop_order' AND p.post_status IN ({$in}) AND p.post_date>=%s AND p.post_date<%s AND p.post_date_gmt>=%s AND p.post_date_gmt<%s GROUP BY k",array_merge($st,[$la,$lb,$a,$b])),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$in} to same %s (liczba stanów); wartości przez prepare
            }else{
                $rows=$wpdb->get_results($wpdb->prepare("SELECT p.post_status AS k, COUNT(*) AS n, SUM(CAST(m.meta_value AS DECIMAL(20,4))) AS s FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_order_total' WHERE p.post_type='shop_order' AND p.post_status IN ({$in}) AND p.post_date>=%s AND p.post_date<%s AND p.post_date_gmt>=%s AND p.post_date_gmt<%s AND {$w[0]} GROUP BY p.post_status",array_merge($st,[$la,$lb,$a,$b],$w[1])),ARRAY_A); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$in} to same %s (liczba stanów); wartości przez prepare
            }
        }
        $out=[];
        foreach((array)$rows as $r){
            $k=$bucket?(int)$r['k']:preg_replace('/^wc-/','',(string)$r['k']);
            $out[$k]=[(int)$r['n'],(float)$r['s']];
        }
        return $out;
    }
    private static function sum_statuses($agg,$statuses){
        $n=0;$sum=0.0;
        foreach($statuses as $st)if(isset($agg[$st])){$n+=$agg[$st][0];$sum+=$agg[$st][1];}
        return [$n,$sum];
    }
    /** Zamówienie skrócone; dane kupującego tylko przy zgodzie telefonu i tylko {nazwa, miasto}. */
    private static function order_short($o,$s,$names){
        $created=$o->get_date_created();
        $buyer=null;
        if($s['dane_kupujacych']){
            $name=trim($o->get_billing_first_name().' '.$o->get_billing_last_name());
            if($name==='')$name=trim($o->get_shipping_first_name().' '.$o->get_shipping_last_name());
            if($name==='')$name=(string)$o->get_billing_company();
            $buyer=['nazwa'=>self::txt($name,80),'miasto'=>self::txt($o->get_shipping_city()?:$o->get_billing_city(),60)];
        }
        $st=(string)$o->get_status();
        return ['id'=>(int)$o->get_id(),'numer'=>self::txt($o->get_order_number(),30),'czas'=>$created?$created->format(DATE_ATOM):'','kwota'=>self::amount($o->get_total(),$s,(string)$o->get_currency()),
            'stan'=>$st,'stan_nazwa'=>$names[$st]??self::txt(wc_get_order_status_name($st),60),'stan_kolor'=>self::status_info()['statusy'][$st]['kolor']??null,'dostawa'=>self::txt($o->get_shipping_method(),120),'platnosc'=>self::txt($o->get_payment_method_title(),80),
            'kraj'=>strtoupper(self::txt($o->get_shipping_country()?:$o->get_billing_country(),2)),'kupujacy'=>$buyer,'kanal'=>self::order_channel($o,$s)]+self::order_marks($o);
    }
    /**
     * 1.6.8 (lista jak w MG Zamówieniach 1.0, prośba MG OMS Desktop 0.9.8): do 3 pozycji z miniaturą, znaczniki (opłacone, pobranie,
     * przesyłka, uwaga klienta bez treści), od kiedy w obecnym stanie (dziennik MG Zamówień) i „wyślij do”. Bez danych kupującego.
     */
    private static function order_marks($o){
        $items=$o->get_items('line_item');
        $short=[];
        foreach(array_slice($items,0,3) as $item){
            $p=is_callable([$item,'get_product'])?$item->get_product():null;
            $short[]=['nazwa'=>self::txt($item->get_name(),200),'ilosc'=>(int)$item->get_quantity(),'miniatura'=>self::product_image($p,'woocommerce_thumbnail')];
        }
        $since=method_exists('MGOMS_Orders_Log','status_since')?self::call(['MGOMS_Orders_Log','status_since'],(int)$o->get_id(),(string)$o->get_status()):null;
        $by=self::ship_by($o);
        return ['pozycje_skrot'=>$short,'pozycji_wiecej'=>max(0,count($items)-3),'oplacone'=>(bool)$o->is_paid(),'pobranie'=>self::is_cod($o),
            'przesylka'=>self::order_shipments($o)!==[],'notatka_klienta'=>trim((string)$o->get_customer_note())!=='',
            'w_statusie_od'=>is_int($since)&&$since>0?gmdate('c',$since):null,'wyslij_do'=>$by?wp_date(DATE_ATOM,$by):null];
    }
    /** Adres obrazka produktu (rozmiar WordPressa; wariant bez zdjęcia: produkt główny) albo null. */
    public static function product_image($p,$size){
        if(!$p||!is_callable([$p,'get_image_id']))return null;
        $id=(int)$p->get_image_id();
        if(!$id&&$p->get_parent_id()){$par=wc_get_product($p->get_parent_id());$id=$par?(int)$par->get_image_id():0;}
        $u=$id?wp_get_attachment_image_url($id,$size):'';
        $u=self::link(is_string($u)?$u:'');
        return $u!==''?$u:null;
    }
    /** Za pobraniem: metoda płatności WooCommerce „cod” albo pobranie z Allegro (meta MG Allegro, tylko odczyt). */
    public static function is_cod($o){ return $o->get_payment_method()==='cod'||(string)$o->get_meta('_mga_cod')==='yes'; }
    /** „Wyślij do” z kanału sprzedaży (Unix) albo 0: MG Zamówienia (ship_by, także filtr mgoms_orders_ship_by), bez nich meta MG Allegro. */
    public static function ship_by($o){
        if(method_exists('MGOMS_Orders_Packing','ship_by')){$t=self::call(['MGOMS_Orders_Packing','ship_by'],$o);if(is_numeric($t))return max(0,(int)$t);}
        $raw=(string)$o->get_meta('_mga_ship_by');
        return preg_match('/^\d{9,11}\z/',$raw)?(int)$raw:0;
    }
    /**
     * 1.6.8: punkt odbioru (paczkomat, punkt) {nazwa, kod, adres, kod_pocztowy, miasto} albo null: kod z pól popularnych wtyczek (InPost,
     * MG Allegro), opis z filtra `mgoms_center_pickup_point( ?array $punkt, WC_Order $o )` (moduł przesyłek może podać pełne dane). Tylko odczyt.
     */
    public static function pickup_point($o){
        $code='';
        foreach(['_parcel_machine_id','parcel_machine_id','_paczkomat_id','_mga_pickup_point'] as $k){$v=$o->get_meta($k);if(is_scalar($v)&&trim((string)$v)!==''){$code=(string)$v;break;}}
        $p=$code!==''?['nazwa'=>(string)$o->get_shipping_method(),'kod'=>$code,'adres'=>(string)$o->get_meta('_parcel_machine_desc'),'kod_pocztowy'=>'','miasto'=>'']:null;
        try{$f=apply_filters('mgoms_center_pickup_point',$p,$o);}catch(Throwable $e){$f=$p;}
        if(!is_array($f)||!is_scalar($f['kod']??null)||trim((string)$f['kod'])==='')return null;
        return ['nazwa'=>self::no_email(self::txt($f['nazwa']??'',120)),'kod'=>self::txt($f['kod'],40),'adres'=>self::no_email(self::txt($f['adres']??'',200)),'kod_pocztowy'=>self::txt($f['kod_pocztowy']??'',20),'miasto'=>self::txt($f['miasto']??'',80)];
    }
    /** 1.6.8: dane do faktury (adres rozliczeniowy, firma, NIP z pól popularnych wtyczek), bez e-maila i telefonu; tylko przy „Dane do wysyłki”. */
    public static function invoice_data($o){
        $nip='';
        foreach(['_billing_tax_no','_billing_nip','_billing_vat_number','_vat_number','nip','billing_nip'] as $k){$v=$o->get_meta($k);if(is_scalar($v)&&trim((string)$v)!==''){$nip=(string)$v;break;}}
        return ['nazwa'=>self::txt(trim($o->get_billing_first_name().' '.$o->get_billing_last_name()),120),'firma'=>self::txt($o->get_billing_company(),120),'nip'=>self::txt($nip,30),
            'ulica'=>self::txt(trim($o->get_billing_address_1().' '.$o->get_billing_address_2()),200),'kod'=>self::txt($o->get_billing_postcode(),20),'miasto'=>self::txt($o->get_billing_city(),80),'kraj'=>strtoupper(self::txt($o->get_billing_country(),2))];
    }
    /**
     * Kanały sprzedaży dla telefonu: każdy kanał z metą zamówień (1.3.1, decyzja MENADŻERA 21.11.2026: etykieta {id, nazwa, kolor} to nie dane
     * modułu, tylko skąd jest zamówienie, więc telefon widzi ją także dla modułu spoza swojego zakresu). Konto sprzedawcy tylko z kanału
     * modułu w zakresie telefonu i z uprawnieniem konta do modułu (full()).
     */
    private static function channels($s){
        if(!MGOMS_Center::channels_ready())return [];
        $out=[];
        foreach(MGOMS_Center_Channels::all() as $id=>$c)if($c['zamowienia']!==null)$out[$id]=$c;
        return $out;
    }
    /** Kanał modułu w zakresie telefonu i z uprawnieniem konta do modułu (wtedy z kontem sprzedawcy). */
    private static function full($s,$c){
        $key=md5(wp_json_encode([$s['moduly'],get_current_user_id(),$c['modul']]));
        if(!isset(self::$channels[$key])){
            $mods=self::modules();
            self::$channels[$key]=isset($mods[$c['modul']])&&self::visible($s,$c['modul'])&&self::module_allowed($mods[$c['modul']]);
        }
        return self::$channels[$key];
    }
    private static function channel_out($c){
        // 1.6.8: 'styl' (obrys|pelny) i 'znaczniki' (np. „Smart”, uzupełnia order_channel()).
        return $c===null?['id'=>'sklep','nazwa'=>self::x('Store'),'kolor'=>null,'styl'=>'obrys','znaczniki'=>[]]:['id'=>$c['id'],'nazwa'=>self::txt($c['nazwa'],60),'kolor'=>$c['kolor'],'styl'=>($c['styl']??'')==='pelny'?'pelny':'obrys','znaczniki'=>[]];
    }
    /** Kanał zamówienia dla aplikacji (Kanal z kontem i znacznikami); 1.6.8 publicznie dla pakowania w desktop.php. */
    public static function order_channel_for($o,$s){ return self::order_channel($o,$s); }
    private static function order_channel($o,$s){
        // Konto sprzedawcy w kanale (np. login Allegro): dana sprzedawcy, nie kupującego, więc bez zgody na dane kupujących.
        if(!MGOMS_Center::channels_ready())return self::channel_out(null)+['konto'=>null];
        $c=MGOMS_Center_Channels::order_channel($o);
        if($c===null)return self::channel_out(null)+['konto'=>null];
        if(!isset(self::channels($s)[$c['id']]))return self::channel_out(null)+['konto'=>null];
        $out=self::channel_out($c);
        $out['znaczniki']=MGOMS_Center_Channels::tags($c,$o);
        if(!self::full($s,$c))return $out+['konto'=>null];
        $konto=MGOMS_Center_Channels::account($c,$o);
        return $out+['konto'=>$konto!==''?self::mtxt($konto,60):null];
    }
    private static function is_order($o){
        return $o instanceof WC_Order&&$o->get_type()==='shop_order'&&$o->get_status()!=='checkout-draft';
    }
    private static function zamowienia($req,$s){
        if(!$s['zamowienia'])return self::deny();
        if(!self::wc())return self::none();
        $zakres=self::param($req,'zakres');
        $page=self::param($req,'strona');
        $filter=self::param($req,'stan');
        $kanal=self::param($req,'kanal');
        $grupa=self::param($req,'grupa');
        if($zakres===false||$page===false||$filter===false||$kanal===false||$grupa===false)return self::bad();
        $info=self::status_info();
        $grupa=(string)($grupa??'');
        if($grupa!==''&&!isset($info['grupy'][$grupa]))return self::bad();
        $chs=self::channels($s);
        $kanal=(string)($kanal??'');
        if($kanal!==''&&$kanal!=='sklep'&&!isset($chs[$kanal]))return self::bad();
        if($kanal==='sklep'&&!$chs)$kanal='';
        $zakres=$zakres??'dzis';
        if(!in_array($zakres,['dzis','wczoraj','7dni','wszystkie'],true))return self::bad();
        $page=max(1,min(1000,(int)($page??1)));
        $names=self::statuses();
        $filter=sanitize_key((string)($filter??''));
        if($filter!==''&&!isset($names[$filter]))return self::bad();
        [$from,$to]=self::range($zakres);
        $agg=self::aggregate($from,$to);
        $stany=[];
        $ile=[];
        foreach($names as $k=>$name){
            if(empty($agg[$k][0]))continue;
            $g=$info['statusy'][$k]['grupa']??null;
            $stany[]=['stan'=>$k,'nazwa'=>$name,'ile'=>$agg[$k][0],'kolor'=>$info['statusy'][$k]['kolor']??null,'grupa'=>$g!==null?['id'=>$g,'nazwa'=>$info['grupy'][$g]]:null];
            if($g!==null)$ile[$g]=($ile[$g]??0)+$agg[$k][0];
        }
        // Grupy stanów (1.3.1): w kolejności z modułu, tylko z zamówieniami, dla zakresu dat bez filtrów (jak stany).
        $grupy=[];
        foreach($info['grupy'] as $g=>$gname)if(!empty($ile[$g]))$grupy[]=['id'=>$g,'nazwa'=>$gname,'ile'=>$ile[$g]];
        $list=$filter!==''?[$filter]:array_keys($names);
        // Filtr grupy: tylko stany tej grupy (stan spoza grupy = pusta lista).
        if($grupa!=='')$list=array_values(array_filter($list,static fn($k)=>($info['statusy'][$k]['grupa']??null)===$grupa));
        $narrow=$filter!==''||$grupa!=='';
        $extra=['grupa'=>$grupa,'grupy'=>$grupy];
        // Kanały sprzedaży (1.3.0): liczniki dla zakresu dat bez filtra kanału, jedno zapytanie na kanał (kanałów jest kilka).
        $kanaly=[];
        if($chs){
            foreach(array_merge(array_keys($chs),['sklep']) as $cid){
                $n=self::sum_statuses(self::aggregate($from,$to,false,$cid),array_keys($names))[0];
                if($n>0)$kanaly[]=self::channel_out($cid==='sklep'?null:$chs[$cid])+['ile'=>$n];
            }
        }
        if($kanal!==''){
            // Filtr kanału: lista, liczba i suma tym samym warunkiem w SQL (stronicowanie się zgadza, także w starym zapisie zamówień).
            $cagg=self::aggregate($from,$to,false,$kanal);
            $total=self::sum_statuses($cagg,$list);
            $sum=$narrow?$total[1]:self::sum_statuses($cagg,self::sales())[1];
            $orders=[];
            foreach(self::channel_orders($from,$to,$list,$kanal,$page) as $o)$orders[]=self::order_short($o,$s,$names);
            return ['api'=>self::API,'zakres'=>$zakres,'strona'=>$page,'stron'=>max(1,(int)ceil($total[0]/50)),'razem'=>$total[0],'suma'=>self::amount($sum,$s),'zamowienia'=>$orders,'stan'=>$filter,'stany'=>$stany,'kanal'=>$kanal,'kanaly'=>$kanaly]+$extra;
        }
        // Bez żadnego stanu do pokazania (np. stan spoza wybranej grupy): pusta lista, bez zapytania (pusty filtr stanów WooCommerce = wszystkie).
        if(!$list)return ['api'=>self::API,'zakres'=>$zakres,'strona'=>$page,'stron'=>1,'razem'=>0,'suma'=>self::amount(0,$s),'zamowienia'=>[],'stan'=>$filter,'stany'=>$stany,'kanal'=>'','kanaly'=>$kanaly]+$extra;
        // HPOS: znaczniki czasu (indeks po dacie GMT). Stary zapis: daty dzienne, bo wtedy WooCommerce filtruje po dacie lokalnej, która ma indeks.
        $dates=self::hpos()?$from.'...'.($to-1):wp_date('Y-m-d',$from).'...'.wp_date('Y-m-d',$to-1);
        $q=['type'=>'shop_order','status'=>array_map(static fn($x)=>'wc-'.$x,$list),'limit'=>50,'paged'=>$page,'paginate'=>true,'orderby'=>'date','order'=>'DESC'];
        if($zakres!=='wszystkie')$q['date_created']=$dates; // 1.6.4: „wszystkie” bez warunku daty
        $res=wc_get_orders($q);
        $orders=[];
        foreach((array)($res->orders??[]) as $o)if(self::is_order($o))$orders[]=self::order_short($o,$s,$names);
        $total=self::sum_statuses($agg,$list);
        $sum=$narrow?$total[1]:self::sum_statuses($agg,self::sales())[1];
        return ['api'=>self::API,'zakres'=>$zakres,'strona'=>$page,'stron'=>max(1,(int)($res->max_num_pages??1)),'razem'=>$total[0],'suma'=>self::amount($sum,$s),'zamowienia'=>$orders,'stan'=>$filter,'stany'=>$stany,'kanal'=>'','kanaly'=>$kanaly]+$extra;
    }
    /**
     * 1.6.4: wszystkie stany zamówień WooCommerce (także z zerem) z liczbą zamówień od początku, w grupach i kolejności tablicy MG Zamówień
     * (`mobile.statusy`); stany spoza grup w `bez_grupy` (kolejność WooCommerce). Bez modułu: `grupy` puste, wszystkie stany w `bez_grupy`.
     * Same liczby (bez kwot), jedno zapytanie COUNT według stanu.
     */
    private static function zamowienia_stany($req,$s){
        unset($req);
        if(!$s['zamowienia'])return self::deny();
        if(!self::wc())return self::none();
        $names=self::statuses();
        $info=self::status_info();
        $n=self::count_by_status();
        $row=static fn($k)=>['stan'=>$k,'nazwa'=>$names[$k],'kolor'=>$info['statusy'][$k]['kolor']??null,'ile'=>(int)($n[$k]??0)];
        $groups=[];
        foreach($info['grupy'] as $g=>$gname)$groups[$g]=['id'=>$g,'nazwa'=>$gname,'stany'=>[]];
        $done=[];
        // Kolejność stanów w grupie jak w module (tablica MG Zamówień), potem pozostałe stany tej grupy w kolejności WooCommerce.
        foreach(array_merge(array_keys($info['statusy']),array_keys($names)) as $k){
            $g=$info['statusy'][$k]['grupa']??null;
            if(isset($done[$k])||!isset($names[$k])||$g===null||!isset($groups[$g]))continue;
            $groups[$g]['stany'][]=$row($k);
            $done[$k]=true;
        }
        $rest=[];
        foreach(array_keys($names) as $k)if(!isset($done[$k]))$rest[]=$row($k);
        return ['api'=>self::API,'wszystkie'=>array_sum(array_map(static fn($k)=>(int)($n[$k]??0),array_keys($names))),'grupy'=>array_values($groups),'bez_grupy'=>$rest];
    }
    /** Liczba wszystkich zamówień według stanu (bez wc-), bez zakresu dat. */
    private static function count_by_status(){
        global $wpdb;
        if(self::hpos())$rows=$wpdb->get_results("SELECT status AS k, COUNT(*) AS n FROM {$wpdb->prefix}wc_orders WHERE type='shop_order' GROUP BY status",ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy, bez danych wejściowych
        else $rows=$wpdb->get_results("SELECT post_status AS k, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type='shop_order' GROUP BY post_status",ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- liczba zamówień według stanu, bez danych wejściowych (indeks typ, stan)
        $out=[];
        foreach((array)$rows as $r)$out[preg_replace('/^wc-/','',(string)$r['k'])]=(int)$r['n'];
        return $out;
    }
    /** Strona (50) zamówień kanału w zakresie dat i stanów, od najnowszych: identyfikatory z SQL (z warunkiem kanału), potem obiekty zamówień. */
    private static function channel_orders($from,$to,$list,$kanal,$page){
        global $wpdb;
        $hpos=self::hpos();
        $w=MGOMS_Center_Channels::order_where($kanal,$hpos,$hpos?'o.id':'p.ID');
        if(!$w||!$list)return [];
        $st=array_map(static fn($x)=>'wc-'.$x,$list);
        $in=implode(',',array_fill(0,count($st),'%s'));
        $a=gmdate('Y-m-d H:i:s',(int)$from);
        $b=gmdate('Y-m-d H:i:s',(int)$to);
        $off=($page-1)*50;
        if($hpos){
            $ids=$wpdb->get_col($wpdb->prepare("SELECT o.id FROM {$wpdb->prefix}wc_orders o WHERE o.type='shop_order' AND o.status IN ({$in}) AND o.date_created_gmt>=%s AND o.date_created_gmt<%s AND {$w[0]} ORDER BY o.date_created_gmt DESC, o.id DESC LIMIT 50 OFFSET %d",array_merge($st,[$a,$b],$w[1],[$off]))); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- tabela HPOS z prefiksu bazy; {$in} to same %s, {$w[0]} to warunek kanału ze stałych łącznika i znaczników %s (MGOMS_Center_Channels::order_where, bez danych wejściowych); wartości przez prepare
        }else{
            $la=wp_date('Y-m-d H:i:s',(int)$from-DAY_IN_SECONDS);
            $lb=wp_date('Y-m-d H:i:s',(int)$to+DAY_IN_SECONDS);
            $ids=$wpdb->get_col($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type='shop_order' AND p.post_status IN ({$in}) AND p.post_date>=%s AND p.post_date<%s AND p.post_date_gmt>=%s AND p.post_date_gmt<%s AND {$w[0]} ORDER BY p.post_date_gmt DESC, p.ID DESC LIMIT 50 OFFSET %d",array_merge($st,[$la,$lb,$a,$b],$w[1],[$off]))); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$in} to same %s, {$w[0]} to warunek kanału ze stałych łącznika i znaczników %s (MGOMS_Center_Channels::order_where, bez danych wejściowych); wartości przez prepare
        }
        $ids=array_map('intval',(array)$ids);
        if(!$ids)return [];
        $found=[];
        foreach((array)wc_get_orders(['type'=>'shop_order','post__in'=>$ids,'limit'=>count($ids),'orderby'=>'none']) as $o)if(self::is_order($o))$found[(int)$o->get_id()]=$o;
        $out=[];
        foreach($ids as $id)if(isset($found[$id]))$out[]=$found[$id];
        return $out;
    }
    private static function zamowienie($req,$s){
        if(!$s['zamowienia'])return self::deny();
        if(!self::wc())return self::none();
        $o=wc_get_order((int)self::url_id($req));
        if(!self::is_order($o))return self::none();
        $out=self::order_short($o,$s,self::statuses());
        $cur=(string)$o->get_currency();
        $items=[];
        foreach(array_slice($o->get_items('line_item'),0,200) as $item){
            $p=is_callable([$item,'get_product'])?$item->get_product():null;
            $items[]=['nazwa'=>self::txt($item->get_name(),200),'ilosc'=>(int)$item->get_quantity(),'kwota'=>self::amount((float)$item->get_total()+(float)$item->get_total_tax(),$s,$cur),'sku'=>$p?self::txt($p->get_sku(),60):''];
        }
        $out['pozycje']=$items;
        $out['wysylka']=self::amount((float)$o->get_shipping_total()+(float)$o->get_shipping_tax(),$s,$cur);
        $out['razem']=self::amount($o->get_total(),$s,$cur);
        $out['link']=self::link($o->get_edit_order_url());
        // 1.6.5: opłacone, przesyłki (MG Zamówienia i MG Allegro), ramka Allegro i sekcje modułów (klucz mobile.zamowienie).
        $paid=$o->get_date_paid();
        $out['oplacone']=(bool)$o->is_paid();
        $out['oplacone_kiedy']=$paid?$paid->format(DATE_ATOM):null;
        $out['przesylki']=self::order_shipments($o);
        $sections=self::allegro_frame($o,$s);
        foreach(self::modules() as $id=>$m){
            if(count($sections)>=10||!self::visible($s,$id))continue;
            $cb=self::mobile_cb($m,'zamowienie');
            if($cb)$sections=array_merge($sections,self::sections(self::raw_sections(self::call($cb,(int)$o->get_id())),$s));
        }
        $out['sekcje']=array_slice($sections,0,10);
        // 1.6.7: adres dostawy, uwaga kupującego i notatki tylko z uprawnieniem komputera „Dane do wysyłki” (telefon nigdy); bez niego null.
        $ship=!empty($s['dane_wysylki']);
        $out['adres_dostawy']=$ship?self::shipping_address($o):null;
        // 1.6.10: bez prawa do kwot uwaga i notatki idą bez kwot (moduły wpisują tam kwoty).
        $noamt=empty($s['kwoty']);
        $out['uwaga_kupujacego']=$ship?self::note_text($o->get_customer_note(),1000,$noamt):null;
        $out['notatki']=$ship?self::order_notes($o,$noamt):null;
        // 1.6.8: punkt odbioru i dane do faktury tylko przy „Dane do wysyłki” (decyzja MENADŻERA 29.11.2026: NIE przy zgodzie na dane kupujących).
        $out['punkt_odbioru']=$ship?self::pickup_point($o):null;
        $out['dane_faktury']=$ship?self::invoice_data($o):null;
        return ['api'=>self::API,'zamowienie'=>$out];
    }
    /** 1.6.7: adres dostawy (bez adresu dostawy: adres rozliczeniowy) z telefonem, bez e-maila; tylko przy „Dane do wysyłki”. */
    public static function shipping_address($o){
        if(!$o instanceof WC_Order)return null;
        $t=$o->has_shipping_address()?'shipping':'billing';
        $g=static fn($f)=>is_callable([$o,'get_'.$t.'_'.$f])?(string)call_user_func([$o,'get_'.$t.'_'.$f]):'';
        $phone=(string)(is_callable([$o,'get_shipping_phone'])?$o->get_shipping_phone():'')?:(string)$o->get_billing_phone();
        return ['nazwa'=>self::txt(trim($g('first_name').' '.$g('last_name')),120),'firma'=>self::txt($g('company'),120),'ulica'=>self::txt(trim($g('address_1').' '.$g('address_2')),200),
            'kod'=>self::txt($g('postcode'),20),'miasto'=>self::txt($g('city'),80),'kraj'=>strtoupper(self::txt($g('country'),2)),'telefon'=>self::txt($phone,40)];
    }
    /** 1.6.7: adresy e-mail zakryte („…”): „Dane do wysyłki” obejmują adres, telefon, uwagi i notatki, ale nie e-mail. */
    public static function no_email($t){
        $m=preg_replace('/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/iu','…',(string)$t);
        return is_string($m)?$m:'';
    }
    /** 1.6.7: notatki zamówienia (najnowsze 20): czas, tekst bez HTML, czy dla klienta, kto dodał (system albo osoba). */
    private static function order_notes($o,$noamt=false){
        if(!function_exists('wc_get_order_notes'))return [];
        $out=[];
        foreach(array_slice((array)wc_get_order_notes(['order_id'=>(int)$o->get_id(),'limit'=>20,'orderby'=>'date_created','order'=>'DESC']),0,20) as $n){
            if(!is_object($n))continue;
            $d=$n->date_created??null;
            $out[]=['czas'=>$d instanceof WC_DateTime?$d->format(DATE_ATOM):'','tekst'=>self::note_text((string)($n->content??''),1000,$noamt),'dla_klienta'=>!empty($n->customer_note),'autor'=>self::txt((string)($n->added_by??''),60)];
        }
        return $out;
    }
    /**
     * Numery przesyłek zamówienia (1.6.5): z MG Zamówień (MGOMS_Orders_Shipments::get: InPost, Furgonetka, Apaczka, wpisane ręcznie)
     * i numery wysłane do Allegro (MGA_Shipments::sent); funkcje innych modułów tylko po sprawdzeniu, że są (zasada 7). Bez nich: [].
     */
    private static function order_shipments($o){
        $out=[];
        if(method_exists('MGOMS_Orders_Shipments','get')){
            $list=self::call(['MGOMS_Orders_Shipments','get'],$o);
            foreach(array_slice(is_array($list)?$list:[],0,20) as $sh){
                if(!is_array($sh))continue;
                $n=self::txt($sh['number']??'',60);
                if($n===''||isset($out[$n]))continue;
                $out[$n]=['numer'=>$n,'przewoznik'=>self::txt($sh['carrier']??'',60),'zrodlo'=>self::txt($sh['source_label']??'',60),'stan'=>self::txt($sh['status_label']??'',60),'link'=>is_string($sh['url']??null)&&preg_match('#^https://#',$sh['url'])?esc_url_raw($sh['url']):null];
            }
        }
        if(method_exists('MGA_Shipments','sent')){
            $list=self::call(['MGA_Shipments','sent'],$o);
            foreach(array_slice(is_array($list)?$list:[],0,20) as $n){
                $n=self::txt(is_scalar($n)?(string)$n:'',60);
                if($n!==''&&!isset($out[$n]))$out[$n]=['numer'=>$n,'przewoznik'=>'','zrodlo'=>'Allegro','stan'=>'','link'=>null];
            }
        }
        return array_values($out);
    }
    /**
     * Ramka Allegro (1.6.5, jak w panelu zamówienia MG Allegro): z jego mety zamówienia, bez zmian w MG Allegro (zasada 8: tylko odczyt).
     * Tylko zamówienie z Allegro (`_mga_order_id`), z modułem MG Allegro włączonym i w zakresie telefonu; login kupującego jest daną osobową.
     */
    private static function allegro_frame($o,$s){
        if((string)$o->get_meta('_mga_order_id')==='')return [];
        $mods=self::modules();
        if(!isset($mods['allegro'])||!self::visible($s,'allegro')||!self::module_allowed($mods['allegro']))return [];
        $yes=static fn($v)=>$v==='yes'?self::x('yes'):($v==='no'?self::x('no'):null);
        $rows=[];
        $add=static function($label,$value,$personal=false)use(&$rows){if($value!==null&&$value!=='')$rows[]=[$label,$value,false,'','kwota'=>false,'osobowe'=>$personal];};
        $add(self::x('Buyer on Allegro'),(string)$o->get_meta('_mga_buyer_login'),true);
        $add(self::x('Delivery'),(string)$o->get_meta('_mga_delivery'));
        $add('Smart',$yes((string)$o->get_meta('_mga_smart')));
        $add(self::x('Cash on delivery'),$yes((string)$o->get_meta('_mga_cod')));
        $by=(string)$o->get_meta('_mga_ship_by');
        if(ctype_digit($by)&&(int)$by>0)$add(self::x('Ship by'),(string)wp_date('d.m.Y H:i',(int)$by));
        $pk=(string)$o->get_meta('_mga_packages');
        if(ctype_digit($pk)&&(int)$pk>0)$add(self::x('Packages expected by Allegro'),(string)(int)$pk);
        $add(self::x('Pickup point'),(string)$o->get_meta('_mga_pickup_point'));
        return $rows?self::sections([['tytul'=>'Allegro','wiersze'=>$rows]],$s):[];
    }
    private static function statystyki($req,$s){
        if(!$s['statystyki'])return self::deny();
        if(!self::wc())return self::none();
        $okres=self::param($req,'okres');
        if($okres===false)return self::bad();
        $okres=(int)$okres===30?30:7;
        // Stały klucz (2 minuty); dzień w wartości, żeby po północy nie pokazać wczorajszego „dziś”.
        $day=wp_date('Y-m-d');
        $c=get_transient('mgoms_mob_s_'.$okres);
        if(!is_array($c)||($c['d']??'')!==$day){
            [$from]=self::range('dzien',$okres-1);
            [,$to]=self::range('dzis');
            $days=[];
            for($i=$okres-1;$i>=0;$i--){[$a]=self::range('dzien',$i);$days[wp_date('Y-m-d',$a)]=[0,0.0];}
            foreach(self::aggregate($from,$to,true) as $k=>[$n,$sum]){
                $dk=wp_date('Y-m-d',$k*900);
                if(isset($days[$dk])){$days[$dk][0]+=$n;$days[$dk][1]+=$sum;}
            }
            $now=time();
            $period=static fn($a,$b)=>self::sum_statuses(self::aggregate($a,$b),self::sales());
            [$t0]=self::range('dzis');
            $tz=wp_timezone();
            $ago=static fn($ts,$n)=>(new DateTimeImmutable('@'.$ts))->setTimezone($tz)->modify('-'.$n.' days')->getTimestamp();
            $c=['d'=>$day,'dni'=>$days,'dzis'=>$period($t0,$now+1),'wczoraj_do_teraz'=>$period($ago($t0,1),$ago($now,1)+1),'tydzien_temu_do_teraz'=>$period($ago($t0,7),$ago($now,7)+1),'wczoraj'=>$period($ago($t0,1),$t0)];
            set_transient('mgoms_mob_s_'.$okres,$c,2*MINUTE_IN_SECONDS);
        }
        $dni=[];
        foreach($c['dni'] as $dk=>[$n,$sum])$dni[]=['data'=>$dk,'zamowienia'=>$n,'sprzedaz'=>self::amount($sum,$s)];
        $p=static fn($x)=>['zamowienia'=>$x[0],'sprzedaz'=>self::amount($x[1],$s)];
        return ['api'=>self::API,'okres'=>$okres,'dni'=>$dni,'porownanie'=>['dzis'=>$p($c['dzis']),'wczoraj_do_teraz'=>$p($c['wczoraj_do_teraz']),'tydzien_temu_do_teraz'=>$p($c['tydzien_temu_do_teraz']),'wczoraj'=>$p($c['wczoraj'])]];
    }
    /**
     * Limit zapytań telefonu w oknie minuty: ogólny (`r`, RATE na minutę, w bramce, żeby wykradziony klucz nie obciążał sklepu)
     * i osobny dla szukania i skanera (`q`, 30 na minutę: obciążają bazę bardziej niż reszta, zwłaszcza w sklepie bez HPOS,
     * a zapytania rzadko się powtarzają, więc zamiast pamięci podręcznej jest limit).
     */
    public static function throttle($d,$bucket='q',$max=30){
        $key='mgoms_mob_'.$bucket.'_'.preg_replace('/[^a-f0-9]/','',(string)($d['id']??''));
        $c=get_transient($key);
        $c=is_array($c)&&(int)($c['t']??0)>time()-MINUTE_IN_SECONDS?$c:['t'=>time(),'n'=>0];
        if($c['n']>=$max)return false;
        $c['n']++;
        set_transient($key,$c,MINUTE_IN_SECONDS);
        return true;
    }
    /** Szukanie zamówień: numer (dokładny albo początek), numer przesyłki; od 1.6.10 pola kupującego tylko te, które urządzenie może zobaczyć (imię i nazwisko: „Dane kupujących”; miasto dostawy: „Dane kupujących” albo „Dane do wysyłki”; firma, ulica, pełny e-mail, pełny telefon: tylko „Dane do wysyłki”). Produkty: nazwa, SKU, EAN. */
    private static function szukaj($req,$s,$d){
        $typ=self::param($req,'typ');
        $q=self::param($req,'q');
        if($typ===false||$q===false)return self::bad();
        $q=trim(self::txt($q??'',101));
        $len=function_exists('mb_strlen')?mb_strlen($q):strlen($q);
        if(!in_array($typ,['zamowienia','produkty'],true)||$len<2||$len>100)return self::bad();
        if(!$s[$typ])return self::deny();
        if(!self::wc())return self::none();
        if(!self::throttle($d))return self::limited();
        global $wpdb;
        if($typ==='produkty')return ['api'=>self::API,'produkty'=>array_map(fn($p)=>self::product_short($p,$s),self::find_products($q))];
        $ids=[];
        $like=$wpdb->esc_like($q).'%';
        $hpos=self::hpos();
        if(ctype_digit($q)){
            // Numer zamówienia: dokładny albo początek. Zakresy po kluczu głównym (q, q0–q9, q00–q99, …) zamiast LIKE po całej tabeli.
            if(strlen($q)<=12&&$q[0]!=='0'){
                // Zawsze 12 zakresów (nieużyte są puste: 0..-1), żeby zapytanie było stałym tekstem z samymi znacznikami.
                $args=[];
                for($lo=(int)$q,$hi=(int)$q;$lo<=999999999999&&count($args)<24;$lo*=10,$hi=$hi*10+9){$args[]=$lo;$args[]=$hi;}
                while(count($args)<24){$args[]=0;$args[]=-1;}
                if($hpos)$ids=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}wc_orders WHERE type='shop_order' AND ((id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d) OR (id BETWEEN %d AND %d)) ORDER BY id DESC LIMIT 20",$args))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy; wartości przez prepare
                else $ids=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type='shop_order' AND ((ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d) OR (ID BETWEEN %d AND %d)) ORDER BY ID DESC LIMIT 20",$args))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- wyszukiwanie po numerze, wartości przez prepare
            }
            // Numery nadawane przez wtyczki numeracji (pole _order_number).
            if($hpos)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key='_order_number' AND meta_value LIKE %s ORDER BY order_id DESC LIMIT 20",$like)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy; wartości przez prepare
            else $ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_order_number' AND meta_value LIKE %s ORDER BY post_id DESC LIMIT 20",$like)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- numery zamówień wtyczek numeracji, wartości przez prepare
        }else{
            // 1.6.10: szukanie tylko po polach, które to urządzenie może zobaczyć.
            // Imię i nazwisko: tylko ze zgodą „Dane kupujących” (decyzja właściciela 20.11.2026; tak też opisują to aplikacje). Miasto dostawy: przy „Dane kupujących”
            // albo „Dane do wysyłki”. Firma i ulica: tylko „Dane do wysyłki”. E-mail: tylko „Dane do wysyłki” i wyłącznie pełny, dokładny adres.
            $mid='%'.$wpdb->esc_like($q).'%';
            $wys=!empty($s['dane_wysylki']);
            $kup=!empty($s['dane_kupujacych']);
            $email=strtolower($q); $is_email=(bool)preg_match('/^[^@\\s]+@[^@\\s]+\\.[a-z]{2,}\\z/i',$q);
            if($hpos){
                // Osobne zapytania o stałej treści (bez składania warunków w locie), każde tylko przy swoim uprawnieniu.
                if($kup)$ids=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}wc_order_addresses WHERE address_type='billing' AND (last_name LIKE %s OR first_name LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s) ORDER BY order_id DESC LIMIT 20",$like,$like,$like))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy; wartości przez prepare
                if($kup||$wys)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}wc_order_addresses WHERE address_type='shipping' AND city LIKE %s ORDER BY order_id DESC LIMIT 20",$like)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy; wartości przez prepare
                if($wys)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}wc_order_addresses WHERE (address_type='billing' AND company LIKE %s) OR (address_type='shipping' AND (company LIKE %s OR address_1 LIKE %s)) ORDER BY order_id DESC LIMIT 20",$like,$like,$mid)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy; wartości przez prepare
                if($wys&&$is_email)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}wc_order_addresses WHERE address_type='billing' AND email = %s ORDER BY order_id DESC LIMIT 20",$email)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy; wartości przez prepare
            }else{
                if($kup)$ids=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_billing_last_name','_billing_first_name') AND meta_value LIKE %s ORDER BY post_id DESC LIMIT 20",$like))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- imię i nazwisko tylko przy zgodzie, wartości przez prepare
                if($kup||$wys)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_shipping_city' AND meta_value LIKE %s ORDER BY post_id DESC LIMIT 20",$like)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- miasto dostawy tylko przy prawie do danych kupujących albo danych do wysyłki, wartości przez prepare
                if($wys)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE (meta_key IN ('_billing_company','_shipping_company') AND meta_value LIKE %s) OR (meta_key='_shipping_address_1' AND meta_value LIKE %s) ORDER BY post_id DESC LIMIT 20",$like,$mid)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- firma i ulica tylko z „Dane do wysyłki”, wartości przez prepare
                if($wys&&$is_email)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_billing_email' AND meta_value = %s ORDER BY post_id DESC LIMIT 20",$email)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- e-mail tylko dokładny i tylko z „Dane do wysyłki”, wartości przez prepare
            }
        }
        // 1.6.10: telefon kupującego tylko z „Dane do wysyłki” i tylko pełny numer (co najmniej 9 cyfr).
        $digits=preg_replace('/\D+/','',$q);
        if(!empty($s['dane_wysylki'])&&preg_match('/^\+?[\d\s()-]{9,20}\z/',$q)&&strlen((string)$digits)>=9){
            $ph='%'.$wpdb->esc_like(substr((string)$digits,-9)).'%';
            if($hpos)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}wc_order_addresses WHERE REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+','') LIKE %s ORDER BY order_id DESC LIMIT 20",$ph)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela HPOS z prefiksu bazy; wartości przez prepare
            else $ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_billing_phone','_shipping_phone') AND REPLACE(REPLACE(REPLACE(meta_value,' ',''),'-',''),'+','') LIKE %s ORDER BY post_id DESC LIMIT 20",$ph)))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- telefon tylko z „Dane do wysyłki” i tylko pełny numer, wartości przez prepare
        }
        // 1.6.5: numer przesyłki (MG Zamówienia, InPost, Furgonetka, Allegro, WooCommerce Shipment Tracking); bez danych osobowych, więc bez zgody.
        if(preg_match('/^[A-Za-z0-9-]{8,40}\z/',$q)){
            $tr='%'.$wpdb->esc_like($q).'%';
            $keys=['_mgoms_orders_tracking','tracking_info','_easypack_parcel_tracking','_mga_shipments_sent','_wc_shipment_tracking_items','_tracking_number'];
            $in=implode(',',array_fill(0,count($keys),'%s'));
            if($hpos)$ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT order_id FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key IN ({$in}) AND meta_value LIKE %s ORDER BY order_id DESC LIMIT 20",array_merge($keys,[$tr]))))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- tabela HPOS z prefiksu bazy; {$in} to same %s (stała lista kluczy); wartości przez prepare
            else $ids=array_merge($ids,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ({$in}) AND meta_value LIKE %s ORDER BY post_id DESC LIMIT 20",array_merge($keys,[$tr]))))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- {$in} to same %s (stała lista kluczy); wartości przez prepare
        }
        $out=[];
        $names=self::statuses();
        foreach(array_unique($ids) as $id){
            if(count($out)>=20)break;
            $o=$id>0?wc_get_order($id):null;
            if(self::is_order($o))$out[$id]=self::order_short($o,$s,$names);
        }
        return ['api'=>self::API,'zamowienia'=>array_values($out)];
    }

    /* ----- Produkty ----- */

    /** Produkty o danym EAN. WooCommerce 9.2+ trzyma EAN w tabeli z indeksem; gdy tam go nie ma (pole zapisane wprost), szukamy po polu produktu. */
    private static function ean_ids($ean){
        global $wpdb;
        if(defined('WC_VERSION')&&version_compare(WC_VERSION,'9.2','>=')&&!empty($wpdb->wc_product_meta_lookup)){
            $ids=$wpdb->get_col($wpdb->prepare("SELECT l.product_id FROM {$wpdb->wc_product_meta_lookup} l JOIN {$wpdb->posts} p ON p.ID=l.product_id WHERE l.global_unique_id=%s AND p.post_status<>'trash' LIMIT 20",$ean)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela WooCommerce z $wpdb; wartości przez prepare
            if(is_array($ids)&&$ids)return array_map('intval',$ids);
        }
        // 1.6.5: także EAN z popularnych wtyczek (`_ean`, `_gtin`); `_mg_importownik_ean` to prywatna kopia Importownika (zasady: EAN 15.11.2026), nie czytamy.
        return array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.meta_key IN ('_global_unique_id','_ean','_gtin') AND pm.meta_value=%s AND p.post_type IN ('product','product_variation') AND p.post_status<>'trash' LIMIT 20",$ean))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery -- EAN (wspólna dana rodziny: _global_unique_id), wartości przez prepare
    }
    private static function find_products($q){
        $ids=preg_match('/^\d{8,14}\z/',$q)?self::ean_ids($q):[];
        if(class_exists('WC_Data_Store')){
            try{$ids=array_merge($ids,(array)WC_Data_Store::load('product')->search_products($q,'',true,true,20));}catch(Throwable $e){} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- wyszukiwarka WooCommerce niedostępna: zostają wyniki EAN
        }
        $out=[];
        foreach(array_unique(array_map('intval',$ids)) as $id){
            if($id<1||count($out)>=20)continue;
            $p=wc_get_product($id);
            if($p&&$p->get_status()!=='trash')$out[$id]=$p;
        }
        return array_values($out);
    }
    private static function product_short($p,$s){
        $id=(int)$p->get_id();
        $ean=method_exists($p,'get_global_unique_id')?(string)$p->get_global_unique_id():(string)get_post_meta($id,'_global_unique_id',true);
        $regular=(string)$p->get_regular_price();
        $price=$regular!==''?$regular:(string)$p->get_price();
        $sale=$p->is_on_sale()?(string)$p->get_sale_price():'';
        $manage=(bool)$p->managing_stock();
        $parent=(int)$p->get_parent_id();
        return ['id'=>$id,'nazwa'=>self::txt($p->get_name(),200),'sku'=>self::txt($p->get_sku(),60),'ean'=>self::txt($ean,14),'cena'=>$price!==''?self::amount($price,$s):null,
            'cena_promocyjna'=>$sale!==''?self::amount($sale,$s):null,'stan'=>$manage&&$p->get_stock_quantity()!==null?(int)$p->get_stock_quantity():null,'zarzadza_stanem'=>$manage,
            'status'=>(string)$p->get_status(),'link'=>self::link(admin_url('post.php?post='.($parent?:$id).'&action=edit'))];
    }
    private static function produkty_ean($req,$s,$d){
        if(!$s['produkty'])return self::deny();
        if(!self::wc()||!function_exists('wc_get_product'))return self::none();
        $ean=self::param($req,'ean');
        if(!is_string($ean)||!preg_match('/^\d{8,14}\z/',$ean))return self::bad();
        if(!self::throttle($d))return self::limited();
        $out=[];
        foreach(self::ean_ids($ean) as $id){$p=wc_get_product($id);if($p&&$p->get_status()!=='trash')$out[]=self::product_short($p,$s);}
        return ['api'=>self::API,'produkty'=>$out];
    }
    private static function produkt($req,$s){
        if(!$s['produkty'])return self::deny();
        if(!self::wc()||!function_exists('wc_get_product'))return self::none();
        $p=wc_get_product((int)self::url_id($req));
        if(!$p||$p->get_status()==='trash')return self::none();
        $out=self::product_short($p,$s);
        $sections=[];
        foreach(self::modules(true,'dash') as $id=>$m){
            $cb=self::visible($s,$id)?self::mobile_cb($m,'produkt'):null;
            if($cb)$sections=array_merge($sections,self::sections(self::raw_sections(self::call($cb,(int)$p->get_id())),$s));
        }
        $out['sekcje']=array_slice($sections,0,10);
        return ['api'=>self::API,'produkt'=>$out];
    }

    /* ----- Kompletacja (MG Zamówienia, lokalizacje z MG Magazyn) ----- */

    private static function kompletacja($req,$s){
        if(!$s['kompletacja'])return self::deny();
        $source=null;
        $mods=self::modules();
        foreach($mods as $id=>$m)if(self::mobile_cb($m,'kompletacja')){$source=$id;break;}
        if($source===null||!self::wc())return self::none();
        if(!self::visible($s,$source))return self::deny();
        $ids=array_values(array_filter(array_slice(array_unique(array_map('intval',(array)self::call(self::mobile_cb($mods[$source],'kompletacja')))),0,300),static fn($i)=>$i>0));
        // Jedno wczytanie wszystkich zamówień (WooCommerce ładuje wtedy hurtem pozycje i produkty) zamiast setek pojedynczych zapytań.
        $found=[];
        if($ids)foreach((array)wc_get_orders(['type'=>'shop_order','post__in'=>$ids,'limit'=>count($ids),'orderby'=>'none']) as $o)if(self::is_order($o))$found[(int)$o->get_id()]=$o;
        $orders=[];
        $products=[];
        foreach($ids as $oid){
            if(!isset($found[$oid]))continue;
            $o=$found[$oid];
            $rows=[];
            foreach($o->get_items('line_item') as $item){
                $pid=(int)($item->get_variation_id()?:$item->get_product_id());
                $p=$pid?wc_get_product($pid):null;
                $ean=$p?(method_exists($p,'get_global_unique_id')?(string)$p->get_global_unique_id():(string)get_post_meta($pid,'_global_unique_id',true)):'';
                // 1.6.5: zestaw MG Magazyn (MGM_Zestawy, po sprawdzeniu, że jest): zamiast zestawu jego składniki z ilością razy liczba zestawów.
                $kit=$pid?self::kit_parts($pid):[];
                if($kit){
                    foreach($kit as [$cid,$cq]){
                        $c=wc_get_product($cid);
                        if(!$c)continue;
                        $cean=method_exists($c,'get_global_unique_id')?(string)$c->get_global_unique_id():(string)get_post_meta($cid,'_global_unique_id',true);
                        $rows[]=['produkt_id'=>$cid,'nazwa'=>self::txt($c->get_name(),200),'sku'=>self::txt($c->get_sku(),60),'ean'=>self::txt($cean,14),'ilosc'=>(int)$item->get_quantity()*$cq,'lokalizacja'=>'','zestaw'=>self::txt($item->get_name(),200)];
                        $products[$cid]=true;
                    }
                    continue;
                }
                $rows[]=['produkt_id'=>$pid,'nazwa'=>self::txt($item->get_name(),200),'sku'=>$p?self::txt($p->get_sku(),60):'','ean'=>self::txt($ean,14),'ilosc'=>(int)$item->get_quantity(),'lokalizacja'=>'','zestaw'=>null];
                if($pid)$products[$pid]=true;
            }
            $orders[]=['id'=>(int)$o->get_id(),'numer'=>self::txt($o->get_order_number(),30),'pozycje'=>$rows];
        }
        $loc=[];
        foreach($mods as $id=>$m){
            $cb=self::visible($s,$id)?self::mobile_cb($m,'lokalizacje'):null;
            if($cb&&$products)foreach((array)self::call($cb,array_keys($products)) as $pid=>$l)if(is_scalar($l)&&!isset($loc[(int)$pid]))$loc[(int)$pid]=self::txt($l,40);
        }
        $all=[];
        foreach($orders as &$o){
            foreach($o['pozycje'] as &$r){
                $r['lokalizacja']=$loc[$r['produkt_id']]??'';
                $k=$r['produkt_id']?:'n:'.$r['nazwa'];
                if(!isset($all[$k]))$all[$k]=$r+['zamowienia'=>[]];
                else $all[$k]['ilosc']+=$r['ilosc'];
                if(!in_array($o['numer'],$all[$k]['zamowienia'],true))$all[$k]['zamowienia'][]=$o['numer'];
            }
            unset($r);
        }
        unset($o);
        $all=array_values($all);
        usort($all,static fn($a,$b)=>[$a['lokalizacja']==='',$a['lokalizacja'],$a['nazwa']]<=>[$b['lokalizacja']==='',$b['lokalizacja'],$b['nazwa']]);
        // 1.6.6: liczba wszystkich zamówień do kompletacji (MG Zamówienia, mobile.kompletacja_razem), także ponad pokazane 300.
        $tot=self::mobile_cb($mods[$source],'kompletacja_razem');
        $n=$tot?self::call($tot):null;
        return ['api'=>self::API,'zamowienia'=>$orders,'zbiorczo'=>$all,'razem'=>is_numeric($n)?max(count($orders),(int)$n):count($orders)];
    }

    /** Skład zestawu MG Magazyn [[id składnika, ilość], …] albo [] (produkt nie jest zestawem albo MG Magazyn wyłączony); najwyżej 50 składników. */
    private static function kit_parts($pid){
        if(!method_exists('MGM_Zestawy','czy_zestaw')||!method_exists('MGM_Zestawy','sklad'))return [];
        if(!self::call(['MGM_Zestawy','czy_zestaw'],$pid))return [];
        $out=[];
        foreach(array_slice((array)self::call(['MGM_Zestawy','sklad'],$pid),0,50) as $w)if(is_array($w)&&(int)($w[0]??0)>0&&(int)($w[1]??0)>0)$out[]=[(int)$w[0],(int)$w[1]];
        return $out;
    }

    /* ----- Stan sklepu ----- */

    /** Problemy, które łącznik sprawdza sam: WP-Cron i zaległe zadania Action Scheduler (starsze niż godzina). */
    private static function center_problems(){
        $out=[];
        $now=time();
        $cron=function_exists('_get_cron_array')?_get_cron_array():[];
        $first=is_array($cron)&&$cron?(int)min(array_keys($cron)):0;
        if($first&&$first<$now-HOUR_IN_SECONDS)$out[]=['id'=>'center.wp_cron','modul'=>'center','waga'=>'blad','tekst'=>self::x('WP-Cron has not run for over an hour: scheduled tasks of WordPress and the modules are waiting.'),'od'=>$first+HOUR_IN_SECONDS,'link'=>self::link(admin_url('site-health.php'))];
        if(function_exists('as_get_scheduled_actions')&&class_exists('ActionScheduler_Store')){
            try{
                $ids=as_get_scheduled_actions(['status'=>ActionScheduler_Store::STATUS_PENDING,'date'=>gmdate('Y-m-d H:i:s',$now-HOUR_IN_SECONDS),'date_compare'=>'<=','per_page'=>100,'orderby'=>'date','order'=>'ASC'],'ids');
                if($ids){
                    $date=ActionScheduler::store()->fetch_action((int)reset($ids))->get_schedule()->get_date();
                    $od=$date instanceof DateTimeInterface?$date->getTimestamp()+HOUR_IN_SECONDS:$now;
                    $out[]=['id'=>'center.kolejka','modul'=>'center','waga'=>'uwaga','tekst'=>sprintf(self::x('WooCommerce task queue: %d tasks have been waiting for over an hour.'),count($ids)),'od'=>$od,'link'=>self::link(admin_url('admin.php?page=wc-status&tab=action-scheduler&status=past-due'))];
                }
            }catch(Throwable $e){} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Action Scheduler niedostępny: bez tego sprawdzenia
        }
        return $out;
    }
    /**
     * Problemy modułów (klucz mobile.stan) w postaci surowej, pamiętane 60 s dla osoby i języka. Id problemu musi zaczynać się
     * od id modułu (`allegro.synchronizacja`), więc moduł nie zgłosi problemu pod cudzym id.
     */
    private static function problems_raw(){
        return self::cached('mgoms_mob_m_'.md5(get_current_user_id().'|'.self::$lang),MINUTE_IN_SECONDS,static function(){
            $out=[];
            foreach(self::modules() as $id=>$m){
                $cb=self::mobile_cb($m,'stan');
                if(!$cb)continue;
                foreach(array_slice((array)self::call($cb),0,20) as $p){
                    if(!is_array($p))continue;
                    $pid=$p[0]??($p['id']??'');
                    if(!is_string($pid)||!preg_match('/^'.preg_quote((string)$id,'/').'\.[a-z0-9_.-]{1,60}\z/',$pid))continue;
                    $od=$p[3]??($p['od']??0);
                    $od=is_numeric($od)?(int)$od:(is_string($od)?(int)strtotime($od):0);
                    $out[]=['id'=>$pid,'modul'=>(string)$id,'waga'=>(($p[1]??($p['waga']??''))==='blad')?'blad':'uwaga','tekst'=>self::txt($p[2]??($p['tekst']??''),2000),'od'=>max(0,$od),'link'=>self::link($p[4]??($p['link']??'')),'safe'=>self::safe($p),'osobowe'=>!empty($p['osobowe'])];
                }
            }
            return $out;
        });
    }
    /**
     * Problemy modułów widocznych dla telefonu. Pełny tekst dostaje telefon z prawem do kwot albo gdy moduł oznaczył problem
     * 'kwota' => false; problem z danymi osobowymi ('osobowe' => true) tylko przy zgodzie na dane kupujących. W pozostałych
     * przypadkach zostaje nazwa rodzaju albo ogólne „Problem w module …”. Pole `powiadomienie` to tekst do zdarzenia
     * (zawsze bez danych osobowych i kwot).
     */
    private static function module_problems($s,$kinds){
        $out=[];
        $mods=self::modules();
        foreach(self::problems_raw() as $p){
            if(!self::visible($s,$p['modul']))continue;
            $generic=isset($kinds[$p['id']])?$kinds[$p['id']]['nazwa']:sprintf(self::x('Problem in the %s module'),self::txt(preg_replace('/^MG\s+/u','',(string)($mods[$p['modul']]['name']??$p['modul'])),40));
            $amounts_ok=$s['kwoty']||$p['safe'];
            $p['powiadomienie']=($p['osobowe']||!$amounts_ok)?$generic:self::event_text($p['tekst']);
            $p['tekst']=($amounts_ok&&(!$p['osobowe']||$s['dane_kupujacych']))?self::mtxt($p['tekst'],300):$generic;
            unset($p['safe'],$p['osobowe']);
            $out[]=$p;
        }
        return $out;
    }
    private static function stan($req,$s){
        if(!$s['stan'])return self::deny();
        $out=[];
        foreach(array_merge(self::center_problems(),self::module_problems($s,self::kinds($s))) as $p){
            unset($p['powiadomienie']);
            $p['od']=wp_date(DATE_ATOM,$p['od']>0?$p['od']:time());
            $out[]=$p;
        }
        return ['api'=>self::API,'problemy'=>$out];
    }

    /* ----- Zdarzenia do powiadomień ----- */

    /**
     * Rodzaje zdarzeń: WooCommerce (z zakresem zamówień), stan sklepu (z zakresem stanu) i rodzaje widocznych modułów.
     * Id rodzaju modułu musi zaczynać się od id modułu (`allegro.zwrot`), więc `woo.*` i `center.*` należą tylko do łącznika,
     * a moduł nie przejmie rodzaju innego modułu. Nazwa rodzaju nigdy nie zawiera kwot.
     */
    private static function kinds($s){
        $out=[];
        if($s['zamowienia'])foreach(['woo.zamowienie'=>['New order',true],'woo.zamowienie_cyfrowe'=>['New digital order',true],'woo.do_wyslania'=>['Order paid: ready to ship',false],'woo.zwrot'=>['Refund or cancellation',true]] as $id=>[$name,$on])$out[$id]=['id'=>$id,'nazwa'=>self::x($name),'modul'=>'center','domyslnie'=>$on];
        if($s['stan'])foreach(['center.wp_cron'=>'WP-Cron is not running','center.kolejka'=>'Task queue is stuck'] as $id=>$name)$out[$id]=['id'=>$id,'nazwa'=>self::x($name),'modul'=>'center','domyslnie'=>true];
        foreach(self::modules() as $mid=>$m){
            if(!self::visible($s,$mid)||!is_array($m['mobile']['rodzaje']??null)||!self::module_allowed($m))continue;
            foreach(array_slice($m['mobile']['rodzaje'],0,30,true) as $k=>$v){
                $id=is_array($v)?($v['id']??''):$k;
                if(!is_string($id)||!preg_match('/^'.preg_quote((string)$mid,'/').'\.[a-z0-9_.-]{1,60}\z/',$id)||isset($out[$id]))continue;
                $out[$id]=['id'=>$id,'nazwa'=>self::cut(self::scrub(self::mtxt(is_array($v)?($v['nazwa']??$id):$v,200)),80),'modul'=>(string)$mid,'domyslnie'=>is_array($v)?!empty($v['domyslnie']):false];
            }
        }
        return $out;
    }
    private static function rodzaje($req,$s){
        return ['api'=>self::API,'rodzaje'=>array_values(self::kinds($s))];
    }
    /** Zdarzenia WooCommerce z dziennika łącznika. Odczyt prosto z bazy (dziennik jest dopisywany z pominięciem pamięci podręcznej). */
    private static function event_lines(){
        $out=[];
        foreach(explode("\n",(string)self::raw(self::OPT_EVENTS)) as $line){
            $e=$line!==''?json_decode($line,true):null;
            if(is_array($e)&&isset($e['t'],$e['r'],$e['o']))$out[]=$e;
        }
        return $out;
    }
    private static function woo_events($from,$s){
        $out=[];
        foreach(self::event_lines() as $e){
            if((int)$e['t']<$from)continue;
            $num=self::txt($e['n']??$e['o'],30);
            $texts=['woo.zamowienie'=>'New order no. %s','woo.zamowienie_cyfrowe'=>'New digital order no. %s (no packing)','woo.do_wyslania'=>'Order no. %s paid: ready to ship','woo.zwrot'=>!empty($e['c'])?'Order no. %s cancelled':'Order no. %s refunded'];
            if(!is_string($e['r'])||!isset($texts[$e['r']]))continue;
            $out[]=['id'=>$e['r'].':'.(int)$e['o'].':'.(int)$e['t'],'rodzaj'=>$e['r'],'czas'=>(int)$e['t'],'tekst'=>sprintf(self::x($texts[$e['r']]),$num),'modul'=>'center','cel'=>'zamowienie:'.(int)$e['o'],'kwota'=>isset($e['g'])?self::amount(((int)$e['g'])/100,$s):null];
        }
        return $out;
    }
    /**
     * Wszystkie zdarzenia od chwili $from. Tekst zdarzenia nigdy nie zawiera danych osobowych ani kwot (kwota tylko w polu `kwota`).
     * Telefon bez prawa do kwot dostaje tekst zdarzenia modułu tylko wtedy, gdy moduł oznaczył je 'kwota' => false; inaczej nazwę rodzaju.
     * Problem stanu staje się zdarzeniem, gdy moduł zgłosił jego id w `rodzaje` (telefon może taki rodzaj wyłączyć) i podał stały czas `od`.
     */
    private static function all_events($from,$s){
        $kinds=self::kinds($s);
        $events=$s['zamowienia']?self::woo_events($from,$s):[];
        if($s['stan']){
            foreach(self::center_problems() as $p)if($p['od']>=$from)$events[]=['id'=>$p['id'].':'.$p['od'],'rodzaj'=>$p['id'],'czas'=>$p['od'],'tekst'=>self::event_text($p['tekst']),'modul'=>'center','cel'=>'stan','kwota'=>null];
            foreach(self::module_problems($s,$kinds) as $p)if($p['od']>0&&$p['od']>=$from&&isset($kinds[$p['id']]))$events[]=['id'=>$p['id'].':'.$p['od'],'rodzaj'=>$p['id'],'czas'=>$p['od'],'tekst'=>$p['powiadomienie'],'modul'=>$p['modul'],'cel'=>'stan','kwota'=>null];
        }
        foreach(self::modules() as $mid=>$m){
            $cb=self::visible($s,$mid)?self::mobile_cb($m,'zdarzenia'):null;
            if(!$cb)continue;
            foreach(array_slice((array)self::call($cb,$from),0,200) as $e){
                $kind=is_array($e)&&is_string($e['rodzaj']??null)?$e['rodzaj']:'';
                if($kind===''||!isset($kinds[$kind])||$kinds[$kind]['modul']!==(string)$mid)continue;
                $t=$e['czas']??0;
                $t=is_numeric($t)?(int)$t:(is_string($t)?(int)strtotime($t):0);
                $id=is_string($e['id']??null)&&preg_match('/^[A-Za-z0-9._:-]{1,40}\z/',$e['id'])?$e['id']:md5((string)wp_json_encode($e));
                $cel=is_string($e['cel']??null)?$e['cel']:'';
                if(!preg_match('/^(zamowienie:\d{1,12}|karta:[a-z0-9_-]{1,40}|stan)\z/',$cel)||(strpos($cel,'zamowienie:')===0&&!$s['zamowienia'])||(strpos($cel,'karta:')===0&&!self::visible($s,substr($cel,6)))||($cel==='stan'&&!$s['stan']))$cel='';
                $generic=!empty($e['dane_osobowe'])||(!$s['kwoty']&&!self::safe($e));
                $events[]=['id'=>$mid.':'.$id,'rodzaj'=>$kind,'czas'=>$t,'tekst'=>$generic?$kinds[$kind]['nazwa']:self::event_text($e['tekst']??''),'modul'=>(string)$mid,'cel'=>$cel,'kwota'=>isset($e['kwota'])&&is_numeric($e['kwota'])?self::amount($e['kwota'],$s):null];
            }
        }
        return $events;
    }
    /**
     * Kursor „<czas>.<pominięte>”: zdarzenia od tej sekundy, z pominięciem już wysłanych z tej samej sekundy. Najwyżej 50 na stronę.
     * Bez `od`: bieżący kursor i pusta lista (punkt startu po dodaniu sklepu). Zdarzenia starsze niż 7 dni nie wracają.
     */
    private static function zdarzenia($req,$s){
        $now=time();
        $od=self::param($req,'od');
        if($od===false)return self::bad();
        if($od===null||$od==='')return ['api'=>self::API,'kursor'=>$now.'.0','zdarzenia'=>[],'wiecej'=>false];
        if(!preg_match('/^(\d{1,12})\.(\d{1,4})\z/',$od,$m))return self::bad();
        [$t,$skip]=[(int)$m[1],(int)$m[2]];
        if($t<$now-7*DAY_IN_SECONDS){$t=$now-7*DAY_IN_SECONDS;$skip=0;}
        if($t>$now){$t=$now;$skip=0;}
        $events=array_filter(self::all_events($t,$s),static fn($e)=>$e['czas']>=$t&&$e['czas']<=$now);
        usort($events,static fn($a,$b)=>[$a['czas'],$a['id']]<=>[$b['czas'],$b['id']]);
        $left=$skip;
        $events=array_values(array_filter($events,static function($e)use($t,&$left){if($e['czas']===$t&&$left>0){$left--;return false;}return true;}));
        $page=array_slice($events,0,50);
        $more=count($events)>50;
        $end=$more?end($page)['czas']:$now;
        $same=count(array_filter($page,static fn($e)=>$e['czas']===$end))+($end===$t?$skip:0);
        foreach($page as &$e){$e['czas']=wp_date(DATE_ATOM,$e['czas']);if($e['cel']==='')unset($e['cel']);}
        unset($e);
        return ['api'=>self::API,'kursor'=>$end.'.'.$same,'zdarzenia'=>$page,'wiecej'=>$more];
    }

    /* ----- Dziennik zdarzeń WooCommerce (zapis przy zmianie stanu zamówienia, tylko gdy sklep ma telefony) ----- */

    /**
     * Dopisuje wiersz jednym zapytaniem („utwórz albo dopisz”), więc dwa zamówienia w tej samej chwili nie nadpisują się.
     * $once: znacznik powtórki sprawdzany po stronie bazy (to samo „nowe zamówienie” nie trafi dwa razy), bez wczytywania dziennika.
     * Dziennik trzyma 7 dni i najwyżej ok. 64 kB (przy zamówieniu baza przepisuje cały wiersz, więc ma być mały).
     */
    private static function append($row,$once=''){
        global $wpdb;
        $line=wp_json_encode($row)."\n";
        if($once!=='')$wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=IF(INSTR(option_value,%s)>0,option_value,CONCAT(option_value,%s))",self::OPT_EVENTS,$line,$once,$line)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomowe „utwórz albo dopisz” do własnej opcji łącznika
        else $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=CONCAT(option_value,%s)",self::OPT_EVENTS,$line,$line)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomowe „utwórz albo dopisz” do własnej opcji łącznika
        self::forget(self::OPT_EVENTS);
        self::prune();
    }
    /**
     * Przycinanie od początku: SUBSTRING zostawia koniec, więc wiersz dopisany w tej chwili przez inne żądanie zostaje, a warunek
     * na początek wartości sprawia, że z dwóch równoległych przycięć wykona się jedno. Sprawdzenie kosztuje jedno małe zapytanie.
     */
    private static function prune(){
        global $wpdb;
        $head=$wpdb->get_row($wpdb->prepare("SELECT LENGTH(option_value) AS n, LEFT(option_value,120) AS h FROM {$wpdb->options} WHERE option_name=%s",self::OPT_EVENTS),ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- rozmiar i początek własnej opcji łącznika
        if(!is_array($head))return;
        $limit=time()-7*DAY_IN_SECONDS;
        $first=json_decode((string)strtok((string)$head['h'],"\n"),true);
        if((int)$head['n']<64000&&is_array($first)&&(int)($first['t']??0)>=$limit)return;
        $raw=(string)self::raw(self::OPT_EVENTS);
        $target=strlen($raw)>=64000?48000:PHP_INT_MAX;
        $cut=0;
        foreach(explode("\n",$raw) as $line){
            $e=json_decode($line,true);
            if(is_array($e)&&(int)($e['t']??0)>=$limit&&strlen($raw)-$cut<$target)break;
            $cut+=strlen($line)+1;
        }
        $cut=min($cut,strlen($raw));
        if($cut<1)return;
        $guard=substr($raw,0,64);
        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=SUBSTRING(option_value,%d) WHERE option_name=%s AND LEFT(option_value,%d)=%s",$cut+1,self::OPT_EVENTS,strlen($guard),$guard)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- przycięcie własnej opcji łącznika bez utraty dopisanych wierszy
        self::forget(self::OPT_EVENTS);
    }
    private static function digital($order){
        $items=$order->get_items('line_item');
        if(!$items)return false;
        foreach($items as $item){
            $p=$item->get_product();
            if(!$p||!($p->is_virtual()||$p->is_downloadable()))return false;
        }
        return true;
    }
    /** Jedno żądanie zapisuje najwyżej 30 zdarzeń: masowa zmiana stanu albo import nie zasypie telefonu powiadomieniami ani bazy zapisami. */
    private static function record($order,$kind,$extra=[],$once=''){
        if(self::$recorded>=30)return;
        self::$recorded++;
        self::append(['t'=>time(),'r'=>$kind,'o'=>(int)$order->get_id(),'n'=>self::cut((string)$order->get_order_number(),30),'g'=>(int)round((float)$order->get_total()*100)]+$extra,$once);
    }
    /** „Nowe zamówienie” raz na zamówienie (znacznik w wierszu), z pominięciem zamówień starszych niż 7 dni (import historii). */
    private static function record_new($order){
        if($order->get_type()!=='shop_order')return;
        $created=$order->get_date_created();
        if($created&&time()-$created->getTimestamp()>7*DAY_IN_SECONDS)return;
        $once='"k":"n'.(int)$order->get_id().'"';
        self::record($order,self::digital($order)?'woo.zamowienie_cyfrowe':'woo.zamowienie',['k'=>'n'.(int)$order->get_id()],$once);
    }
    /** Nowe zamówienie = pierwsze wejście w stan sprzedaży; opłacone po wstrzymaniu = do wysłania; zwrot albo anulowanie po sprzedaży. Błąd nigdy nie zatrzymuje kasy. */
    public static function on_status($order_id,$from,$to,$order=null){
        try{
            $order=$order instanceof WC_Order?$order:wc_get_order($order_id);
            if(!$order instanceof WC_Order||$order->get_type()!=='shop_order')return;
            $sales=self::sales();
            if(in_array($to,$sales,true)&&!in_array($from,$sales,true))self::record_new($order);
            elseif($from==='on-hold'&&$to==='processing')self::record($order,'woo.do_wyslania');
            elseif(in_array($to,['refunded','cancelled'],true)&&in_array($from,$sales,true))self::record($order,'woo.zwrot',$to==='cancelled'?['c'=>1]:[]);
        }catch(Throwable $e){} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- powiadomienie to dodatek: błąd nie może zatrzymać zamówienia
    }
    /** Zamówienie utworzone od razu w stanie sprzedaży (panel, import z Allegro); gdy potem przyjdzie też zmiana stanu, znacznik w wierszu nie dopuści powtórki. */
    public static function on_new_order($order_id,$order=null){
        try{
            $order=$order instanceof WC_Order?$order:wc_get_order($order_id);
            if($order instanceof WC_Order&&in_array($order->get_status(),self::sales(),true))self::record_new($order);
        }catch(Throwable $e){} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- powiadomienie to dodatek: błąd nie może zatrzymać zamówienia
    }
}
