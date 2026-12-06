<?php
if(!defined('ABSPATH'))exit;

/**
 * MG OMS Center: wspólna pozycja w menu WordPressa i pulpit modułów MG.
 * Moduł zgłasza się filtrem mgoms_center_modules:
 *   $modules['importownik']=['name'=>..., 'version'=>..., 'page'=>slug, 'callback'=>callable, 'tile'=>callable];
 * Kafelek zwraca ['status'=>'ok|warning|error|idle','text'=>..., 'facts'=>[[etykieta,wartość],...], 'link'=>adres].
 * Teksty (od 1.0.4): źródło po angielsku, tłumaczenie polskie w stałej PL (język panelu pl_*), inne języki filtrem
 * mgoms_center_text ($text, $english, $locale). Bez pliku .mo i własnej domeny tekstów, więc łącznik
 * nie zależy od żadnego modułu i nie miesza domen tekstów wtyczki w katalogu WordPress.org.
 */
final class MGOMS_Center {
    const VERSION='1.7.0';
    const SLUG='mgoms-center';
    const SHOP='https://mgoms.pl';
    /** Publiczna lista najnowszych wersji modułów (bez danych sklepu w zapytaniu). */
    const VERSIONS_URL='https://mgoms.pl/wp-json/mg-programy/v1/wersje';
    const ACCOUNT_URL='https://mgoms.pl/moje-konto/downloads/';
    /** Zgoda na sprawdzanie wersji: '' (nie pytano), 'yes', 'no'. Pytamy raz na pulpicie, zmiana w zakładce Ustawienia (od 1.0.10). */
    const OPT_UPDATES='mgoms_center_updates';
    /** Menu boczne MG OMS Center zawsze rozwinięte: 'yes' (domyślnie) albo 'no'. */
    const OPT_MENU_OPEN='mgoms_center_menu_open';
    /** Od 1.0.14: ukrycie kart modułów, których klient nie ma ('yes'/'no', domyślnie 'no'). */
    const OPT_HIDE_OTHERS='mgoms_center_hide_others';
    /** Od 1.0.14: kto widzi pulpit: 'shop' (administrator i kierownik sklepu, domyślnie) albo 'admin' (tylko administrator). */
    const OPT_ACCESS='mgoms_center_access';
    /** Od 1.0.14: pulpit MG OMS jako strona startowa po zalogowaniu ('yes'/'no', domyślnie 'no'). */
    const OPT_START='mgoms_center_start_page';
    /** 1.3.5 (polecenie właściciela 27.11.2026): numer wersji przy modułach w menu bocznym ('yes'/'no', domyślnie 'no'); zmienia tylko administrator. */
    const OPT_MENU_VERSION='mgoms_center_menu_version';
    /** 1.2.0: „aktywne do” dla telefonów z aplikacją MG OMS Mobile (znacznik czasu, autoload); brak albo przeszłość = sklep nie ma działającego telefonu. */
    const OPT_MOBILE_ON='mgoms_center_mobile_on';
    /** 1.2.0: do kiedy (znacznik czasu, autoload) punkt aplikacji odpowiada 401 po odebraniu dostępu, gdy nie ma już żadnego telefonu. */
    const OPT_MOBILE_REVOKED='mgoms_center_mobile_odebrane';
    /** Kolejność modułów w menu i na pulpicie, osobno dla każdego użytkownika (meta użytkownika, od 1.0.19). */
    const META_ORDER='mgoms_center_menu_order';
    /** Kolejność kart na pulpicie dla użytkownika, niezależna od menu (polecenie użytkownika 15.11.2026, łącznik 1.0.26). */
    const META_DASH_ORDER='mgoms_center_dash_order';
    /** Kolor akcentowy każdego modułu (decyzja użytkownika 14.11.2026, CLAUDE.md „Wspólny wygląd modułów”, zgłoszenie #22). */
    const COLORS=['zamowienia'=>'#E91E8C','importownik'=>'#22B8D9','filtrownik'=>'#1E88E5','wyszukiwacz'=>'#14B8A6','cennik'=>'#D9661F','allegro'=>'#FF6A00','b2b'=>'#94A3B8','raporty'=>'#22C55E','agent'=>'#A855F7','magazyn'=>'#F5A623','social'=>'#F67280','porownywarki'=>'#84CC16','blog'=>'#FACC15','reklama'=>'#6366F1'];
    /** Krótki podpis nad nazwą modułu na karcie pulpitu (tekst angielski, polski w PL). */
    const TAGLINES=['zamowienia'=>'From payment to shipping','importownik'=>'Products from wholesalers','filtrownik'=>'Filters and bulk editing','wyszukiwacz'=>'Shop filters and search','cennik'=>'Prices and promotions','allegro'=>'Selling on Allegro','b2b'=>'Sales to businesses','raporty'=>'What to do now','agent'=>'AI assistant in your shop','magazyn'=>'Know what is on the shelf','social'=>'Posts about your products'];
    /** Wspólny klucz AI dla modułów MG (decyzja użytkownika 12.11.2026): opcje z szyfrogramem, poza kopiami ustawień. */
    const OPT_AI='mgoms_center_ai_';
    /** 1.7.0: wygląd pulpitu na osobę (meta użytkownika): jasny (domyślnie), ciemny albo jak system. */
    const META_THEME='mgoms_center_motyw';
    /** Wersja umowy zadań modułów dla MG Agenta (pomysly/mg-agent.md, „Umowa zadań modułów, wersja 1”, decyzja użytkownika 12.11.2026). */
    const UMOWA=1;
    /** Wspólne kody błędów zadań; każdy inny kod łącznik zamienia na `blad`. */
    const TASK_ERRORS=['brak_uprawnien','zle_parametry','nie_znaleziono','konflikt','limit','niedostepne','blad'];
    /** Nazwy, które łącznik sam dokłada do argumentów zadania; moduł nie może tak nazwać parametru ani `podglad_przez`. */
    const TASK_RESERVED=['operacja','wiersze','cofnij','na_probe','zadanie'];
    const TASK_TYPES=['liczba','tekst','tak_nie','wybor','lista_id','data','kwota','procent'];
    const AI_PROVIDERS=['openai'=>'OpenAI','anthropic'=>'Claude (Anthropic)','google'=>'Gemini (Google)','local'=>'Own server compatible with OpenAI'];
    /** Zakładki strony MG OMS Center (parametr tab). */
    const TABS=['dashboard'=>'Dashboard','apps'=>'Employees and apps','settings'=>'Settings','faq'=>'FAQ','changelog'=>'Changelog','about'=>'About MG OMS'];
    const CACHE_VERSIONS='mgoms_center_versions';
    /** Pełna lista modułów MG: pulpit pokazuje też te, których klient nie ma. Nazwa i opis po angielsku, PL niżej. */
    const CATALOG=[
        'zamowienia'=>['page'=>'mg-zamowienia','name'=>'MG Orders','folder'=>'mg-orders','state'=>'soon','text'=>'Order fulfillment desk: board by status, quick preview, pick list and tracking numbers. Free.'],
        'importownik'=>['page'=>'mg-importownik','name'=>'MG Importownik','folder'=>'mg-importownik','state'=>'available','text'=>'Product import from wholesaler XML and CSV files: prices, stock, images, variants, AI and integrations.'],
        'filtrownik'=>['page'=>'mg-filtrownik','name'=>'MG Filtrownik','folder'=>'mg-filtrownik','state'=>'available','text'=>'Filters, search and bulk editing for the WooCommerce product list.'],
        'wyszukiwacz'=>['page'=>'mg-wyszukiwacz','name'=>'MG Wyszukiwacz','folder'=>'mg-wyszukiwacz','state'=>'available','text'=>'Product filters for shoppers, built from the attributes, categories, brands and prices your store already has.'],
        'cennik'=>['page'=>'mg-cennik','name'=>'MG Cennik','folder'=>'mg-cennik','state'=>'available','text'=>'Planned price changes in WooCommerce and a promotion bar for shoppers: lower price only until a date, new price from a date.'],
        'allegro'=>['page'=>'mg-allegro','name'=>'MG Allegro','folder'=>'mg-allegro','state'=>'soon','text'=>'List WooCommerce products on Allegro, sync prices and stock, and import Allegro orders.'],
        'b2b'=>['page'=>'mg-b2b','name'=>'MG B2B','folder'=>'mg-b2b','state'=>'available','text'=>'Business accounts for WooCommerce: VAT number check, account approval and B2B prices.'],
        'raporty'=>['page'=>'mg-raporty','name'=>'MG Raporty','folder'=>'mg-raporty','state'=>'available','text'=>'Reports that tell you what to do: margin and profit, what to reorder, what is not selling and what shoppers could not find.'],
        'agent'=>['page'=>'mg-agent','name'=>'MG Agent','folder'=>'mg-agent','state'=>'soon','text'=>'AI assistant: commands by voice, text and buttons, always with a preview and undo.'],
        'magazyn'=>['page'=>'mg-magazyn','name'=>'MG Magazyn','folder'=>'mg-magazyn','state'=>'soon','text'=>'Stock levels and product locations in one place.'],
    ];
    /** Tłumaczenie polskie: klucz to tekst angielski. */
    const PL=[
        // 1.7.0: nowe Ustawienia i motyw
        'Settings sections'=>'Sekcje ustawień',
        '%d MG modules'=>'Moduły MG: %d',
        'dashboard %s'=>'pulpit %s',
        'yours'=>'Twoja',
        'admin + manager'=>'admin + kierownik',
        'on'=>'włączone',
        '%d key'=>'kluczy: %d',
        'Appearance'=>'Wygląd',
        'Security'=>'Bezpieczeństwo',
        'Connections'=>'Połączenia',
        'Tools'=>'Narzędzia',
        'Menu and dashboard'=>'Menu i pulpit',
        'Order of modules'=>'Kolejność modułów',
        'Access to the dashboard'=>'Dostęp do pulpitu',
        'New versions'=>'Nowe wersje',
        'AI key'=>'Klucz AI',
        'Settings backup'=>'Kopia ustawień',
        'Side menu'=>'Menu boczne',
        'left side of the panel'=>'lewa strona panelu',
        'module cards'=>'karty modułów',
        'Light or dark look: the switch next to the tabs, saved for you only.'=>'Jasny albo ciemny wygląd: przełącznik obok zakładek, zapamiętany tylko dla Ciebie.',
        'only an administrator changes it'=>'zmienia tylko administrator',
        'Phones and computers added by a shop manager wait while access is for administrators only.'=>'Telefony i komputery dodane przez kierownika sklepu czekają, dopóki dostęp jest tylko dla administratorów.',
        'New versions of modules'=>'Nowe wersje modułów',
        'No unsaved changes'=>'Brak niezapisanych zmian',
        'Unsaved changes: %d'=>'Niezapisane zmiany: %d',
        'Undo changes'=>'Cofnij zmiany',
        'Look of the dashboard'=>'Wygląd pulpitu',
        'Light'=>'Jasny',
        'Dark'=>'Ciemny',
        'Like the system'=>'Jak system',
        'How MG OMS Center looks in the WordPress panel. The settings apply to everyone in this store.'=>'Jak MG OMS Center wygląda w panelu WordPressa. Ustawienia dotyczą wszystkich osób w tym sklepie.',
        'Who sees the MG OMS Center menu and dashboard. Each module keeps its own permissions.'=>'Kto widzi menu MG OMS Center i pulpit. Każdy moduł ma swoje uprawnienia.',
        'The only contact with mgoms.pl: the list of the latest version numbers, with your consent.'=>'Jedyny kontakt z mgoms.pl: lista numerów najnowszych wersji, za Twoją zgodą.',
        'Enter the key once and every MG module with AI uses it. A module can still have its own key, which then takes priority.'=>'Wpisz klucz raz, a użyje go każdy moduł MG z AI. Moduł może mieć własny klucz, który ma wtedy pierwszeństwo.',
        'One click downloads the settings of every MG module. Each file is restored in its own module, always with a preview and undo.'=>'Jednym kliknięciem pobierasz ustawienia każdego modułu MG. Każdy plik wczytujesz w jego module, zawsze z podglądem i cofnięciem.',
        'Dashboard'=>'Pulpit',
        'Employees and apps'=>'Pracownicy i aplikacje',
        'Employees and apps - MG OMS Center'=>'Pracownicy i aplikacje - MG OMS Center',
        'Phones, computers and employee accounts are in the tab'=>'Telefony, komputery i konta pracowników są w zakładce',
        'From payment to shipping'=>'Od wpłaty do wysyłki',
        'Products from wholesalers'=>'Produkty z hurtowni',
        'Filters and bulk editing'=>'Filtry i edycja masowa',
        'Shop filters and search'=>'Filtry i wyszukiwarka sklepu',
        'Prices and promotions'=>'Ceny i promocje',
        'Selling on Allegro'=>'Sprzedaż na Allegro',
        'Sales to businesses'=>'Sprzedaż dla firm',
        'What to do now'=>'Co zrobić teraz',
        'AI assistant in your shop'=>'Asystent AI w Twoim sklepie',
        'Know what is on the shelf'=>'Wiesz, co masz na półce',
        'Posts about your products'=>'Posty o Twoich produktach',
        'modules'=>'moduły',
        'all good'=>'w porządku',
        'need attention'=>'do uwagi',
        'Order of cards on the dashboard'=>'Kolejność kart na pulpicie',
        'Only for your account. Independent of the order in the side menu: until you change it, the cards follow the menu order.'=>'Tylko dla Twojego konta. Niezależna od kolejności w menu bocznym: dopóki jej nie zmienisz, karty idą jak menu.',
        'Only for your account: other users keep their own order. The Dashboard always stays at the top.'=>'Tylko dla Twojego konta: inni użytkownicy mają swoją kolejność. Pulpit zostaje zawsze na górze.',
        'Same as the menu'=>'Jak w menu',
        'Other MG modules work together with yours when you add them.'=>'Pozostałe moduły MG współpracują z Twoimi, gdy je dodasz.',
        'See all modules'=>'Zobacz moduły',
        'Dashboard - MG OMS Center'=>'Pulpit - MG OMS Center',
        'Module error: could not read its status. Open the module to see the details.'=>'Błąd modułu: nie udało się odczytać stanu. Otwórz moduł, aby sprawdzić szczegóły.',
        'MG modules dashboard'=>'Pulpit modułów MG',
        'OMS for WordPress - everything under control.'=>'System OMS dla WordPressa - masz wszystko pod kontrolą.',
        'Your modules'=>'Twoje moduły',
        'You have no MG module enabled yet.'=>'Nie masz jeszcze włączonego modułu MG.',
        'All good'=>'W porządku',
        'Needs attention'=>'Wymaga uwagi',
        'Error'=>'Błąd',
        'No active tasks'=>'Bez aktywnych zadań',
        'Open %s'=>'Otwórz %s',
        'Other MG modules'=>'Pozostałe moduły MG',
        'Each module is a separate plugin with a one-time fee per company. Add only the ones you need.'=>'Każdy moduł to osobna wtyczka z jednorazową opłatą na firmę. Dodajesz tylko te, których potrzebujesz.',
        'Disabled'=>'Wyłączony',
        'Coming soon'=>'Wkrótce',
        'Paid add-on'=>'Dodatek płatny',
        'Enable %s'=>'Włącz %s',
        'See what we are planning'=>'Zobacz, co planujemy',
        'Learn more'=>'Poznaj moduł',
        'Together with MG Allegro'=>'Razem z MG Allegro',
        'Planned with MG Allegro'=>'Planowane razem z MG Allegro',
        'Channel icons and the "not on Allegro" filter on the product list, with bulk listing on Allegro after a preview.'=>'Ikonki kanałów i filtr „nie ma na Allegro” na liście produktów oraz masowe wystawianie na Allegro po podglądzie.',
        'Stock reserved for Allegro, so the last item is not sold twice.'=>'Rezerwa stanu dla Allegro, żeby ostatnia sztuka nie sprzedała się dwa razy.',
        'Bundles, product locations and a log of every stock change.'=>'Zestawy, lokalizacje produktów i dziennik każdej zmiany stanu.',
        ' (opens in a new tab)'=>' (otwiera się w nowej karcie)',
        'MG Orders'=>'MG Zamówienia',
        'Product import from wholesaler XML and CSV files: prices, stock, images, variants, AI and integrations.'=>'Import produktów z plików XML i CSV hurtowni: ceny, stany, zdjęcia, warianty, AI i integracje.',
        'Filters, search and bulk editing for the WooCommerce product list.'=>'Filtry, wyszukiwanie i edycja masowa listy produktów WooCommerce.',
        'Product filters for shoppers, built from the attributes, categories, brands and prices your store already has.'=>'Filtry produktów dla klientów na sklepie, zbudowane z atrybutów, kategorii, marek i cen, które sklep już ma.',
        'List WooCommerce products on Allegro, sync prices and stock, and import Allegro orders.'=>'Wystawianie ofert na Allegro z produktów WooCommerce, ceny i stany oraz zamówienia z Allegro.',
        'AI assistant: commands by voice, text and buttons, always with a preview and undo.'=>'Asystent AI: polecenia głosem, tekstem i przyciskami, zawsze z podglądem i cofnięciem zmian.',
        'Order fulfillment desk: board by status, quick preview, pick list and tracking numbers. Free.'=>'Biurko realizacji zamówień: tablica statusów, szybki podgląd, lista kompletacji i numery przesyłek. Za darmo.',
        'Planned price changes in WooCommerce and a promotion bar for shoppers: lower price only until a date, new price from a date.'=>'Planowane zmiany cen w WooCommerce i pasek promocji dla klientów: niższa cena tylko do wybranej daty, nowa cena od wybranej daty.',
        'Stock levels and product locations in one place.'=>'Stany magazynowe i lokalizacje towaru w jednym miejscu.',
        'Business accounts for WooCommerce: VAT number check, account approval and B2B prices.'=>'Konta firmowe w WooCommerce: sprawdzanie NIP, zatwierdzanie kont i ceny B2B.',
        'Reports that tell you what to do: margin and profit, what to reorder, what is not selling and what shoppers could not find.'=>'Raporty, które mówią, co zrobić: marża i zysk, co zamówić, co zalega i czego klienci nie znaleźli.',
        'Check for new versions of MG modules?'=>'Sprawdzać nowe wersje modułów MG?',
        'Once a day the dashboard downloads the list of the latest version numbers from mgoms.pl. Nothing about your store is sent. You can change this at any time in the Settings tab.'=>'Raz na dobę pulpit pobiera z mgoms.pl listę numerów najnowszych wersji. Nic o Twoim sklepie nie jest wysyłane. Możesz to zmienić w każdej chwili w zakładce Ustawienia.',
        'Yes, check'=>'Tak, sprawdzaj',
        'No, thanks'=>'Nie, dziękuję',
        'New version %s is available.'=>'Dostępna jest nowa wersja %s.',
        'Download it in My account on mgoms.pl'=>'Pobierz ją w Moje konto na mgoms.pl',
        'Settings'=>'Ustawienia',
        'Phone app'=>'Aplikacja na telefon',
        'Desktop app'=>'Aplikacja na komputer',
        'This account works only in the MG OMS Desktop app.'=>'To konto działa tylko w aplikacji MG OMS Desktop.',
        'to ship'=>'do wysłania',
        'sales today'=>'sprzedaż dziś',
        'orders today'=>'zamówienia dziś',
        '%d orders, yesterday %s'=>'zamówienia: %d, wczoraj %s',
        'yesterday %d'=>'wczoraj %d',
        'Changelog'=>'Dziennik zmian',
        'About MG OMS'=>'O MG OMS',
        'FAQ'=>'FAQ',
        'Search the FAQ'=>'Szukaj w pytaniach',
        'No matching questions.'=>'Brak pasujących pytań.',
        'Basic principles of MG OMS'=>'Podstawowe założenia MG OMS',
        'MG modules'=>'Moduły MG',
        'See all modules on mgoms.pl'=>'Zobacz wszystkie moduły na mgoms.pl',
        'Questions and answers'=>'Pytania i odpowiedzi',
        'MG OMS Center tabs'=>'Zakładki MG OMS Center',
        'Version %s - see the changelog'=>'Wersja %s - zobacz dziennik zmian',
        'Settings saved.'=>'Ustawienia zapisane.',
        'Check for new versions of MG modules'=>'Sprawdzaj nowe wersje modułów MG',
        'Once a day the dashboard downloads the list of the latest version numbers from mgoms.pl and shows a newer version next to the module. Nothing about your store is sent.'=>'Raz na dobę pulpit pobiera z mgoms.pl listę numerów najnowszych wersji i pokazuje nowszą wersję przy module. Nic o Twoim sklepie nie jest wysyłane.',
        'Keep the MG OMS Center menu expanded'=>'Menu MG OMS Center zawsze rozwinięte',
        'Show the version number next to modules in the menu'=>'Pokaż numer wersji przy modułach w menu',
        'In the side menu each MG module shows the version of the installed plugin, for example "Magazyn 1.0.0". The setting applies to everyone in this store.'=>'W menu bocznym przy każdym module MG widać wersję zainstalowanej wtyczki, np. „Magazyn 1.0.0”. Ustawienie dotyczy wszystkich w tym sklepie.',
        'Only an administrator can change this setting.'=>'To ustawienie zmienia tylko administrator.',
        'The list of MG modules in the side menu is visible on every admin page. When off, it opens like other WordPress menus.'=>'Lista modułów MG w menu bocznym jest widoczna na każdej stronie panelu. Po wyłączeniu rozwija się jak inne menu WordPressa.',
        'Save settings'=>'Zapisz ustawienia',
        'Order of modules in the menu'=>'Kolejność modułów w menu',
        'Order saved.'=>'Kolejność zapisana.',
        'You need at least two MG modules to change their order.'=>'Kolejność ustawisz, gdy masz co najmniej dwa moduły MG.',
        'Position of %s'=>'Pozycja: %s',
        'Move %s up'=>'Przesuń %s wyżej',
        'Move %s down'=>'Przesuń %s niżej',
        'Save order'=>'Zapisz kolejność',
        'Restore default order'=>'Przywróć domyślną',
        'There is no such task.'=>'Nie ma takiego zadania.',
        'Missing value: %s.'=>'Brak wartości: %s.',
        '%s must be a number.'=>'%s musi być liczbą.',
        '%s cannot be negative.'=>'%s nie może być ujemne.',
        '%s must be text.'=>'%s musi być tekstem.',
        '%s is too long.'=>'%s jest za długie.',
        '%s must be yes or no.'=>'%s musi być tak albo nie.',
        '%s must be a list of IDs.'=>'%s musi być listą numerów ID.',
        '%1$s: at most %2$d items.'=>'%1$s: najwyżej %2$d pozycji.',
        '%s must be a date (YYYY-MM-DD).'=>'%s musi być datą (RRRR-MM-DD).',
        '%s has a value that is not allowed.'=>'%s ma niedozwoloną wartość.',
        '%1$s cannot be lower than %2$s.'=>'%1$s nie może być mniejsze niż %2$s.',
        '%1$s cannot be higher than %2$s.'=>'%1$s nie może być większe niż %2$s.',
        'You do not have permission to do this.'=>'Nie masz uprawnień do tej czynności.',
        'This step does not exist for this task.'=>'Tego kroku nie ma w tym zadaniu.',
        'This change cannot be undone.'=>'Tej zmiany nie da się cofnąć.',
        'The module reported an error. Open the module to see the details.'=>'Moduł zgłosił błąd. Otwórz moduł, żeby zobaczyć szczegóły.',
        'AI key for MG modules'=>'Klucz AI dla modułów MG',
        'AI settings saved.'=>'Ustawienia AI zapisane.',
        'This server cannot encrypt the key (OpenSSL with AES-256-GCM is missing). The key was not saved.'=>'Ten serwer nie potrafi zaszyfrować klucza (brak OpenSSL z AES-256-GCM). Klucz nie został zapisany.',
        'Some keys have a wrong format and were not saved. An OpenAI key starts with sk-, a Claude key with sk-ant-, a Gemini key with AIza.'=>'Część kluczy ma zły format i nie została zapisana. Klucz OpenAI zaczyna się od sk-, klucz Claude od sk-ant-, a klucz Gemini od AIza.',
        'Enter the key once and every MG module with AI uses it. A module can still have its own key, which then takes priority. The key is stored encrypted, is never shown in full and is not included in settings backups.'=>'Wpisz klucz raz, a użyje go każdy moduł MG z AI. Moduł może mieć też własny klucz, który ma wtedy pierwszeństwo. Klucz jest zapisany zaszyfrowany, nigdy nie pokazujemy go w całości i nie trafia do kopii ustawień.',
        'OpenAI'=>'OpenAI',
        'Claude (Anthropic)'=>'Claude (Anthropic)',
        'Own server compatible with OpenAI'=>'Własny serwer zgodny z OpenAI',
        'Saved key %s - leave empty to keep it'=>'Zapisany klucz %s - zostaw puste, żeby go zachować',
        'No key'=>'Brak klucza',
        'The saved key cannot be read (WordPress security keys changed). Enter it again.'=>'Nie da się odczytać zapisanego klucza (zmieniły się klucze bezpieczeństwa WordPressa). Wpisz go ponownie.',
        'Delete key'=>'Usuń klucz',
        'Own server address'=>'Adres własnego serwera',
        'Own server model'=>'Model własnego serwera',
        'Save AI settings'=>'Zapisz ustawienia AI',
        'contact@mgoms.pl'=>'kontakt@mgoms.pl',
        'Open the MG OMS dashboard after logging in'=>'Po zalogowaniu otwieraj pulpit MG OMS',
        'After logging in you land on the MG OMS dashboard instead of the WordPress Dashboard. Links to a specific page still open that page.'=>'Po zalogowaniu trafiasz na pulpit MG OMS zamiast do Kokpitu WordPressa. Link do konkretnej strony dalej otwiera tę stronę.',
        'Hide MG modules you do not have'=>'Ukryj moduły MG, których nie masz',
        'The dashboard and the FAQ show only your modules, without cards and links to other MG modules. Useful for agencies preparing a store for a client.'=>'Pulpit i FAQ pokazują tylko Twoje moduły, bez kart i linków do innych modułów MG. Przydatne dla agencji, które przygotowują sklep dla klienta.',
        'Who can see the dashboard'=>'Kto widzi pulpit',
        'Administrators and shop managers'=>'Administratorzy i kierownicy sklepu',
        'Administrators only'=>'Tylko administratorzy',
        'Applies to the MG OMS Center menu and the dashboard. Each module keeps its own permissions.'=>'Dotyczy menu MG OMS Center i pulpitu. Każdy moduł ma dalej swoje własne uprawnienia.',
        'So far %d releases'=>'Dotychczas %d wydań',
        '%d changes'=>'zmian: %d',
        'Installed'=>'Zainstalowana',
        'MG OMS Center is the shared dashboard of the MG modules for WordPress and WooCommerce: one menu, the status of each module at a glance and quick access to its work.'=>'MG OMS Center to wspólny pulpit modułów MG dla WordPressa i WooCommerce: jedno menu, stan każdego modułu na pierwszy rzut oka i szybkie przejście do pracy.',
        'Each module works on its own, better together'=>'Każdy moduł działa sam, a razem lepiej',
        'Every MG module is a separate plugin and works on its own: install only the ones you need. Together they share one menu and one dashboard, and work on the same WordPress and WooCommerce data, so a change made in one module is visible in the others.'=>'Każdy moduł MG to osobna wtyczka i działa samodzielnie: instalujesz tylko te, których potrzebujesz. Razem mają jedno menu i jeden pulpit, i pracują na tych samych danych WordPressa i WooCommerce, więc zmiana zrobiona w jednym module jest widoczna w pozostałych.',
        'The dashboard comes with every MG module. When several modules are installed, the newest copy is used, so there is always one menu.'=>'Pulpit przychodzi z każdym modułem MG. Gdy masz kilka modułów, działa najnowsza kopia, więc menu jest zawsze jedno.',
        'Your data stays in your store'=>'Twoje dane zostają w Twoim sklepie',
        'No activation key, no telemetry and no subscription. The dashboard connects to mgoms.pl only to check for new versions, and only if you allow it in Settings.'=>'Bez klucza aktywacyjnego, telemetrii i abonamentu. Pulpit łączy się z mgoms.pl tylko, żeby sprawdzić nowe wersje, i tylko wtedy, gdy na to pozwolisz w Ustawieniach.',
        'Author'=>'Autor',
        'MG OMS, mgoms.pl. Questions and ideas: the Contact tab in each module or contact@mgoms.pl.'=>'MG OMS, mgoms.pl. Pytania i pomysły: zakładka Kontakt w każdym module albo kontakt@mgoms.pl.',
        'Licence: GPL v2 or later.'=>'Licencja: GPL v2 lub nowsza.',
        'Settings backup of all modules'=>'Kopia ustawień wszystkich modułów',
        'None of the installed MG modules offers a settings backup yet.'=>'Żaden z zainstalowanych modułów MG nie ma jeszcze kopii ustawień.',
        'One click downloads the settings of every MG module below. Each file is restored in its own module (Backup and transfer tab), always with a preview and undo. API keys, passwords and wholesaler file links are not included.'=>'Jednym kliknięciem pobierasz ustawienia wszystkich modułów MG z listy niżej. Każdy plik wczytujesz w jego module (Kopia i przenoszenie), zawsze z podglądem i cofnięciem. Klucze API, hasła i linki do plików hurtowni nie trafiają do kopii.',
        'Download'=>'Pobierz',
        'Download settings backup of all modules'=>'Pobierz kopię ustawień wszystkich modułów',
        'This server cannot create ZIP files, so download each module separately.'=>'Ten serwer nie tworzy plików ZIP, więc pobierz kopię każdego modułu osobno.',
        'WooCommerce plugins'=>'Wtyczki WooCommerce',
        'Version'=>'Wersja',
        'One dashboard, always up to date'=>'Jeden pulpit, zawsze aktualny',
        'Help and contact'=>'Pomoc i kontakt',
        'modules, guides and news'=>'moduły, poradniki i nowości',
        'or the Contact tab in each module'=>'albo zakładka Kontakt w każdym module',
        'My account on mgoms.pl'=>'Moje konto na mgoms.pl',
        'downloads of your modules'=>'pliki Twoich modułów do pobrania',
        // 1.0.27: nowa zakładka O MG OMS
        'MG modules are Polish plugins for running a store: from orders and wholesalers to prices, stock, Allegro and reports.'=>'Moduły MG to polskie wtyczki do prowadzenia sklepu: od zamówień i hurtowni po ceny, magazyn, Allegro i raporty.',
        'One-time fee'=>'Jednorazowa opłata',
        'No subscription'=>'Bez abonamentu',
        'No telemetry'=>'Bez telemetrii',
        'Works without our server'=>'Działa bez naszego serwera',
        'What is new'=>'Co nowego',
        'Questions and answers'=>'Pytania i odpowiedzi',
        'Dashboard settings'=>'Ustawienia pulpitu',
        'Polish team, support in Polish.'=>'Polski zespół, pomoc po polsku.',
        'Our principles'=>'Nasze zasady',
        'Promises we do not change. Every MG module, now and in the future, keeps them the same way.'=>'Obietnice, których nie zmieniamy. Każdy moduł MG, obecny i przyszły, trzyma się ich tak samo.',
        'The software is yours'=>'Program jest Twój',
        'You pay once, with no subscription and no fees per order.'=>'Płacisz raz, bez abonamentu i opłat od zamówień.',
        'Unlimited updates: all future versions of the module included.'=>'Bezterminowe aktualizacje: wszystkie przyszłe wersje modułu w cenie.',
        'No licence key, no activation and no telemetry.'=>'Bez klucza licencyjnego, aktywacji i telemetrii.',
        'Your store does not depend on us'=>'Twój sklep nie zależy od nas',
        'The version you bought always works, also without mgoms.pl.'=>'Kupiona wersja działa zawsze, także bez mgoms.pl.',
        'You connect Allegro, AI and other services on your own accounts and keys, with no middleman.'=>'Allegro, AI i inne usługi łączysz na swoich kontach i kluczach, bez pośrednika.',
        'From mgoms.pl only the list of new versions (with your consent) and the Contact form.'=>'Z mgoms.pl tylko lista nowych wersji (za Twoją zgodą) i formularz Kontakt.',
        'Each module works on its own, more together'=>'Każdy moduł działa sam, razem więcej',
        'Install only what you need.'=>'Instalujesz tylko to, czego potrzebujesz.',
        'A missing module causes no error, it only takes away an extra feature.'=>'Brak innego modułu nie daje błędu, zabiera tylko dodatkową funkcję.',
        'Together: one menu, one dashboard, the same store data.'=>'Razem: jedno menu, jeden pulpit, te same dane sklepu.',
        'Your data under your control'=>'Twoje dane pod kontrolą',
        'Data stays in WordPress and WooCommerce, with no parallel copy.'=>'Dane zostają w WordPressie i WooCommerce, bez równoległej kopii.',
        'Bulk changes: preview, approval and undo.'=>'Zmiany hurtem: podgląd, zatwierdzenie i cofnięcie.',
        'Removing a module keeps its data unless you choose otherwise. GDPR in the WordPress privacy tools.'=>'Usunięcie modułu zostawia dane, chyba że sam zaznaczysz inaczej. RODO w narzędziach prywatności WordPressa.',
        'Your store comes first'=>'Sklep przede wszystkim',
        'A module error will not stop the page, the cart or the checkout.'=>'Błąd modułu nie zatrzyma strony, koszyka ani kasy.',
        'Heavy work runs in the background, in batches.'=>'Ciężka praca idzie w tle, partiami.',
        'No pop-up ads in the WordPress admin.'=>'Bez wyskakujących reklam w panelu WordPressa.',
        'The free MG Orders too'=>'Darmowy MG Zamówienia też',
        'The free module from the WordPress.org directory keeps the same principles, except those about payment.'=>'Darmowy moduł z katalogu WordPress.org trzyma się tych samych zasad, poza tymi o płatności.',
        'Full text of our principles on mgoms.pl'=>'Pełna treść zasad na mgoms.pl',
        'The MG module family'=>'Rodzina modułów MG',
        'Your MG modules'=>'Twoje moduły MG',
        'Each one works on its own. Add only what your store needs.'=>'Każdy działa sam. Dodajesz tylko to, czego potrzebuje Twój sklep.',
        'You have it'=>'Masz',
        'Add-on'=>'Dodatek',
        'Open'=>'Otwórz',
        'See on mgoms.pl'=>'Zobacz na mgoms.pl',
        'On'=>'Włączone',
        'Off'=>'Wyłączone',
        'Not chosen yet'=>'Jeszcze nie wybrano',
        'Dashboard version'=>'Wersja pulpitu',
        'Running copy from'=>'Działa kopia z modułu',
        'MG modules in this store'=>'Moduły MG w sklepie',
        '%1$d of %2$d'=>'%1$d z %2$d',
        'Checking for new versions'=>'Sprawdzanie nowych wersji',
        'Admin language'=>'Język panelu',
        'Store data sent to mgoms.pl'=>'Dane sklepu wysyłane do mgoms.pl',
        'None'=>'Żadne',
        'This installation'=>'Ta instalacja',
        'Useful when you write to support. Nothing is sent: you copy it yourself.'=>'Przydaje się przy zgłoszeniu do pomocy. Nic nie jest wysyłane: kopiujesz to sam.',
        'change'=>'zmień',
        'Copy these details'=>'Kopiuj te dane',
        'Details of this installation'=>'Dane tej instalacji',
        'Copy'=>'Kopiuj',
        'Copied'=>'Skopiowano',
        'Write to us'=>'Napisz do nas',
        'We answer in Polish.'=>'Odpowiadamy po polsku.',
        'Guides and FAQ'=>'Poradniki i FAQ',
        'Guides on mgoms.pl'=>'Poradniki na mgoms.pl',
        'Your account'=>'Twoje konto',
    ];
    /** Niemieckie nazwy zakładek (1.2.1): zgodne z aplikacją MG OMS Mobile i jej opisem w Google Play („Einstellungen → Telefone”). Reszta pulpitu po angielsku. */
    const DE=['Light'=>'Hell','Dark'=>'Dunkel','Like the system'=>'Wie das System','Look of the dashboard'=>'Aussehen des Dashboards','Settings sections'=>'Einstellungsbereiche','Menu and dashboard'=>'Menü und Dashboard','Order of modules'=>'Reihenfolge der Module','Access to the dashboard'=>'Zugriff auf das Dashboard','New versions'=>'Neue Versionen','AI key'=>'KI-Schlüssel','Settings backup'=>'Einstellungssicherung','Appearance'=>'Aussehen','Security'=>'Sicherheit','Connections'=>'Verbindungen','Tools'=>'Werkzeuge','No unsaved changes'=>'Keine ungespeicherten Änderungen','Unsaved changes: %d'=>'Ungespeicherte Änderungen: %d','Undo changes'=>'Änderungen verwerfen','Side menu'=>'Seitenmenü','New versions of modules'=>'Neue Modulversionen','Desktop app'=>'Desktop-App','Dashboard'=>'Dashboard','Employees and apps'=>'Mitarbeitende und Apps','Employees and apps - MG OMS Center'=>'Mitarbeitende und Apps - MG OMS Center','Phones, computers and employee accounts are in the tab'=>'Telefone, Computer und Mitarbeiterkonten finden Sie im Tab','Settings'=>'Einstellungen','Phone app'=>'Handy-App','Changelog'=>'Änderungsprotokoll','About MG OMS'=>'Über MG OMS'];
    private static $dir='';
    private static $ready=false;
    /** Zadania zebrane w tym żądaniu (tasks() woła moduły raz na żądanie). */
    private static $tasks_cache=null;
    /** Tekst w języku użytkownika panelu: polski ze stałej PL, inne języki filtrem, domyślnie angielski. */
    public static function t($en){
        $locale=function_exists('determine_locale')?determine_locale():(function_exists('get_locale')?get_locale():'en_US');
        $text=(strncmp((string)$locale,'pl',2)===0&&isset(self::PL[$en]))?self::PL[$en]:((strncmp((string)$locale,'de',2)===0&&isset(self::DE[$en]))?self::DE[$en]:$en);
        $text=function_exists('apply_filters')?apply_filters('mgoms_center_text',$text,$en,$locale):$text;
        return is_string($text)?$text:$en;
    }
    public static function boot($dir){
        self::$dir=$dir;
        self::$ready=true;
        add_action('admin_menu',[__CLASS__,'menu'],9);
        add_action('admin_enqueue_scripts',[__CLASS__,'assets']);
        add_action('admin_enqueue_scripts',[__CLASS__,'menu_open']);
        add_action('admin_post_mgoms_center_updates',[__CLASS__,'save_updates']);
        add_action('admin_post_mgoms_center_settings',[__CLASS__,'save_settings']);
        add_action('admin_post_mgoms_center_backup',[__CLASS__,'download_backup']);
        add_action('admin_post_mgoms_center_order',[__CLASS__,'save_order']);
        add_action('admin_post_mgoms_center_ai',[__CLASS__,'save_ai']);
        add_action('admin_post_mgoms_center_theme',[__CLASS__,'save_theme']);
        add_filter('admin_body_class',[__CLASS__,'body_class']);
        add_filter('login_redirect',[__CLASS__,'login_redirect'],20,3);
        add_action('load-toplevel_page_'.self::SLUG,[__CLASS__,'old_tabs'],1);
        add_filter('admin_title',[__CLASS__,'apps_title']);
        add_action('wp_ajax_mgoms_center_tour',[__CLASS__,'tour_seen']);
        // 1.2.0: telefony z aplikacją MG OMS Mobile. Część dla aplikacji (mobile.php) jest wczytywana tylko wtedy, gdy sklep ma telefon,
        // który może jeszcze działać, oraz na stronie pulpitu: sklep bez telefonów nie płaci za nią ani zapytaniem, ani pamięcią (także
        // w WP-CLI, gdzie start WordPressa ma limit pamięci z php.ini; kod, który jej potrzebuje, woła MGOMS_Center::mobile()).
        if(self::mobile_on())self::mobile();
        else{
            add_action('load-toplevel_page_'.self::SLUG,[__CLASS__,'mobile'],5);
            // Po odebraniu dostępu ostatniemu telefonowi: przez 30 dni sama bramka (401 „klucz”), żeby aplikacja usunęła sklep.
            if(self::mobile_revoked())add_action('rest_api_init',[__CLASS__,'mobile_gate'],1);
        }
        add_action('rest_api_init',[__CLASS__,'mobile_nocache'],0);
        // 1.4.0: konta „MG Pracownik” (aplikacja MG OMS Desktop) nie wchodzą do WordPressa: logowanie (wp-login, XML-RPC), hasła aplikacji,
        // ciasteczko wydane wcześniej i pasek administracyjny. Sprawdzenie roli bez zapytań (rola jest w danych użytkownika).
        add_filter('authenticate',[__CLASS__,'block_worker'],100);
        add_filter('determine_current_user',[__CLASS__,'no_worker_cookie'],100);
        add_filter('wp_is_application_passwords_available_for_user',[__CLASS__,'no_worker_app_passwords'],10,2);
        // 1.5.1: dziennik pracy MG OMS Desktop: sprzątanie w tle i narzędzia prywatności WordPressa (fundament 13); desktop.php wczytywany dopiero wtedy.
        add_action('mgoms_center_desktop_sprzatanie',[__CLASS__,'desktop_cleanup']);
        add_action('mgoms_center_desktop_sprzatanie_dalej',[__CLASS__,'desktop_cleanup']);
        add_filter('wp_privacy_personal_data_exporters',[__CLASS__,'privacy_exporters']);
        add_filter('wp_privacy_personal_data_erasers',[__CLASS__,'privacy_erasers']);
        add_action('admin_init',[__CLASS__,'privacy_policy']);
    }
    private static function desktop_ready(){ return get_option('mgoms_center_desktop_db','')!==''&&self::mobile()&&self::desktop(); }
    public static function desktop_cleanup(){ if(self::desktop_ready())MGOMS_Center_Desktop::cleanup(); }
    public static function privacy_exporters($list){
        $list=is_array($list)?$list:[];
        $list['mgoms-center-desktop']=['exporter_friendly_name'=>'MG OMS Desktop','callback'=>static fn($email,$page=1)=>self::mobile()&&self::desktop()?MGOMS_Center_Desktop::privacy_export($email,$page):['data'=>[],'done'=>true]];
        return $list;
    }
    public static function privacy_erasers($list){
        $list=is_array($list)?$list:[];
        $list['mgoms-center-desktop']=['eraser_friendly_name'=>'MG OMS Desktop','callback'=>static fn($email,$page=1)=>self::mobile()&&self::desktop()?MGOMS_Center_Desktop::privacy_erase($email,$page):['items_removed'=>false,'items_retained'=>false,'messages'=>[],'done'=>true]];
        return $list;
    }
    public static function privacy_policy(){
        if(!function_exists('wp_add_privacy_policy_content')||get_option('mgoms_center_desktop_db','')==='')return;
        if(self::mobile()&&self::desktop())wp_add_privacy_policy_content('MG OMS Center',MGOMS_Center_Desktop::privacy_policy_text());
    }
    /** Rola kont pracowników aplikacji MG OMS Desktop (bez uprawnień). */
    const WORKER_ROLE='mgoms_pracownik';
    private static function worker($user){ return $user instanceof WP_User&&in_array(self::WORKER_ROLE,(array)$user->roles,true); }
    public static function block_worker($user){
        return self::worker($user)?new WP_Error('mgoms_worker',esc_html(self::t('This account works only in the MG OMS Desktop app.'))):$user;
    }
    public static function no_worker_cookie($user_id){
        return $user_id&&self::worker(get_userdata((int)$user_id))?0:$user_id;
    }
    public static function no_worker_app_passwords($available,$user){
        return self::worker($user)?false:$available;
    }
    /**
     * Czy sklep ma telefon z aplikacją MG OMS Mobile, który może jeszcze działać. Znacznik „aktywne do” (znacznik czasu) jest
     * w opcjach wczytywanych na start (autoload), więc sprawdzenie nie kosztuje zapytania, także gdy opcji nie ma.
     */
    public static function mobile_on(){
        $all=function_exists('wp_load_alloptions')?wp_load_alloptions():[];
        return is_array($all)&&(int)($all[self::OPT_MOBILE_ON]??0)>time();
    }
    /** Czy w ostatnich 30 dniach odebrano dostęp telefonowi (znacznik w opcjach wczytywanych na start, bez zapytania). */
    public static function mobile_revoked(){
        $all=function_exists('wp_load_alloptions')?wp_load_alloptions():[];
        return is_array($all)&&(int)($all[self::OPT_MOBILE_REVOKED]??0)>time();
    }
    /** Sama bramka punktu aplikacji (bez tras), tylko dla żądań do niego: każdy klucz dostaje 401 „klucz”. */
    public static function mobile_gate(){
        if(self::mobile_request()&&self::mobile())MGOMS_Center_Mobile::routes();
    }
    /** Wczytuje część dla aplikacji MG OMS Mobile (plik opcjonalny); jej błąd nie wyłącza pulpitu. */
    /**
     * Kanały sprzedaży (od 1.3.0, standard #42): opis w kanaly.php i zasady/lacznik.md. Moduł, który z nich korzysta (MG Magazyn,
     * MG Zamówienia), sprawdza najpierw method_exists('MGOMS_Center','channels') (starszy łącznik = brak kanałów, zasada 7).
     */
    public static function channels_ready(){
        if(class_exists('MGOMS_Center_Channels',false))return true;
        if(self::$dir===''||!is_file(self::$dir.'/kanaly.php'))return false;
        try{require_once self::$dir.'/kanaly.php';return true;}catch(Throwable $e){return false;}
    }
    /** Zgłoszone kanały: [id => ['id','nazwa','kolor' (#rrggbb albo null),'ikona' (adres albo ''),'modul','zamowienia','oferty','wystaw' (bool: co kanał umie)]]. */
    public static function channels(){
        if(!self::channels_ready())return [];
        return array_map(['MGOMS_Center_Channels','public_info'],MGOMS_Center_Channels::all());
    }
    /** Kanał zamówienia (opis jak w channels() plus 'konto': konto sprzedawcy w kanale albo null, 1.6.8 'znaczniki' [{id, nazwa}] i 'styl') albo null = zwykłe zamówienie sklepu. */
    public static function order_channel($order){
        if(!self::channels_ready())return null;
        $c=MGOMS_Center_Channels::order_channel($order);
        if(!$c)return null;
        $konto=MGOMS_Center_Channels::account($c,$order);
        return MGOMS_Center_Channels::public_info($c)+['konto'=>$konto!==''?$konto:null,'znaczniki'=>MGOMS_Center_Channels::tags($c,$order)];
    }
    /** Stan ofert kanału dla listy produktów (najwyżej 500): [id => ['stan' => jest|zakonczona|blad|kolejka|brak, 'link', 'tekst', 'lista' (od 1.3.4)]]. */
    public static function channel_offers($channel,$product_ids){
        return self::channels_ready()?MGOMS_Center_Channels::offers($channel,$product_ids):[];
    }
    /** Podgląd „wystaw na kanał” (nic nie zmienia): ['dodane','pominiete','adres' (od 1.3.4),'token'] albo null. Token ważny 15 minut, dla tej osoby i tych produktów. */
    public static function channel_list_preview($channel,$product_ids){
        return self::channels_ready()?MGOMS_Center_Channels::list_preview($channel,$product_ids):null;
    }
    /** „Wystaw na kanał” po podglądzie (token z channel_list_preview, jednorazowy): ['dodane','pominiete','adres' (od 1.3.4)] albo null. */
    public static function channel_list($channel,$product_ids,$token){
        return self::channels_ready()?MGOMS_Center_Channels::list_add($channel,$product_ids,$token):null;
    }
    /** 1.4.0: część dla aplikacji MG OMS Desktop (desktop.php: konta, logowanie, pakowanie); wczytywana razem z mobile.php, plik opcjonalny. */
    public static function desktop(){
        if(class_exists('MGOMS_Center_Desktop',false))return true;
        if(self::$dir===''||!is_file(self::$dir.'/desktop.php')||!class_exists('MGOMS_Center_Mobile',false))return false;
        try{
            require_once self::$dir.'/desktop.php';
            MGOMS_Center_Desktop::boot(self::$dir);
            return true;
        }catch(Throwable $e){
            if(defined('WP_DEBUG')&&WP_DEBUG&&function_exists('error_log'))error_log('MG OMS Desktop: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG
            return false;
        }
    }
    public static function mobile(){
        if(class_exists('MGOMS_Center_Mobile',false))return true;
        if(self::$dir===''||!is_file(self::$dir.'/mobile.php'))return false;
        try{
            require_once self::$dir.'/mobile.php';
            MGOMS_Center_Mobile::boot(self::$dir);
            self::desktop();
            return true;
        }catch(Throwable $e){
            if(defined('WP_DEBUG')&&WP_DEBUG&&function_exists('error_log'))error_log('MG OMS Mobile: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG
            return false;
        }
    }
    /** Czy bieżące żądanie idzie do punktu aplikacji MG OMS Mobile (/mgoms-mobile/v1/…), także przez ?rest_route=. */
    public static function mobile_request(){
        if(did_action('parse_request')){
            $path=isset($GLOBALS['wp'])&&is_object($GLOBALS['wp'])?($GLOBALS['wp']->query_vars['rest_route']??''):'';
            return is_string($path)&&(bool)preg_match('#^/mgoms-mobile/v1(?![a-z0-9_.-])#i',$path); // 1.6.10: wszystko, co zaczyna się od przestrzeni i nie jest inną nazwą
        }
        // Serwer REST zbudowany, zanim WordPress rozpoznał żądanie (inna wtyczka): decyduje adres.
        $uri=isset($_SERVER['REQUEST_URI'])?rawurldecode(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']))):'';
        return stripos($uri,'/mgoms-mobile/v1')!==false;
    }
    /**
     * Odpowiedzi punktu aplikacji (także „nie ma takiego punktu”) nigdy nie trafiają do pamięci podręcznej stron: wtyczki cache,
     * serwer, CDN. Klucz telefonu jest we własnym nagłówku, którego pamięć podręczna nie zna, więc bez tych sygnałów odpowiedź
     * mogłaby zostać wydana komuś bez klucza (np. LiteSpeed Cache domyślnie pamięta odpowiedzi REST przez 7 dni).
     */
    public static function mobile_nocache(){
        if(!self::mobile_request())return;
        if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- umowna stała wtyczek pamięci podręcznej stron
        do_action('litespeed_control_set_nocache','MG OMS Mobile'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hak wtyczki LiteSpeed Cache: nie zapamiętuj tej odpowiedzi
        self::mobile_nocache_headers();
    }
    public static function mobile_nocache_headers(){
        static $vary=false;
        if(headers_sent())return;
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('X-Accel-Expires: 0');
        header('CDN-Cache-Control: no-store');
        header('Surrogate-Control: no-store');
        header('X-LiteSpeed-Cache-Control: no-cache');
        if(!$vary){header('Vary: X-MGOMS-Key, X-MGOMS-Session',false);$vary=true;}
    }
    /** 1.7.0: wygląd pulpitu zalogowanej osoby: 'jasny', 'ciemny' albo 'system'. */
    public static function theme(){
        $t=function_exists('get_current_user_id')&&get_current_user_id()?(string)get_user_meta(get_current_user_id(),self::META_THEME,true):'';
        return in_array($t,['ciemny','system'],true)?$t:'jasny';
    }
    /** Klasa motywu na stronie pulpitu (tło całego panelu w ciemnym motywie; ekrany WordPressa poza pulpitem zostają jasne). */
    public static function body_class($classes){
        global $plugin_page;
        if(($plugin_page??'')!==self::SLUG)return $classes;
        $t=self::theme();
        return $t==='jasny'?$classes:$classes.' mgoms-theme-'.$t;
    }
    /** Zapis wyglądu pulpitu: tylko własne konto, każdy, kto widzi pulpit. */
    public static function save_theme(){
        if(!current_user_can(self::capability()))wp_die(esc_html(self::t('Error')),403);
        check_admin_referer('mgoms_center_theme');
        $t=isset($_POST['mgoms_motyw'])?sanitize_key(wp_unslash($_POST['mgoms_motyw'])):'jasny';
        if($t==='jasny')delete_user_meta(get_current_user_id(),self::META_THEME);
        elseif(in_array($t,['ciemny','system'],true))update_user_meta(get_current_user_id(),self::META_THEME,$t);
        $tab=isset($_POST['mgoms_tab'])?sanitize_key(wp_unslash($_POST['mgoms_tab'])):'';
        $sec=isset($_POST['mgoms_sekcja'])?sanitize_key(wp_unslash($_POST['mgoms_sekcja'])):'';
        wp_safe_redirect(self::url().(isset(self::TABS[$tab])&&$tab!=='dashboard'?'&tab='.$tab:'').($sec!==''?'&sekcja='.$sec:''));
        exit;
    }
    /** Przełącznik wyglądu przy zakładkach (formularz bez JavaScriptu). */
    private static function theme_switch($tab){
        $cur=self::theme();
        $sec=isset($_GET['sekcja'])?sanitize_key(wp_unslash($_GET['sekcja'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko powrót do tej samej sekcji
        $out='<form class="mgoms-theme" method="post" action="'.esc_url(admin_url('admin-post.php')).'" aria-label="'.esc_attr(self::t('Look of the dashboard')).'"><input type="hidden" name="action" value="mgoms_center_theme"><input type="hidden" name="mgoms_tab" value="'.esc_attr($tab).'"><input type="hidden" name="mgoms_sekcja" value="'.esc_attr($sec).'">'.wp_nonce_field('mgoms_center_theme','_wpnonce',true,false);
        foreach(['jasny'=>['☀','Light'],'ciemny'=>['🌙','Dark'],'system'=>['◐','Like the system']] as $k=>[$ico,$label])$out.='<button name="mgoms_motyw" value="'.esc_attr($k).'"'.($k===$cur?' class="is-on" aria-pressed="true"':' aria-pressed="false"').'><span aria-hidden="true">'.esc_html($ico).'</span> '.esc_html(self::t($label)).'</button>';
        return $out.'</form>';
    }
    /** Zapis zakładki Ustawienia (nonce i uprawnienia). Niezaznaczone pole oznacza „nie”. */
    public static function save_settings(){
        // 1.6.10: ustawienia tej zakładki działają dla wszystkich osób w sklepie, więc zapisuje je tylko administrator (kierownik sklepu je widzi, ale nie zmienia).
        if(!current_user_can('manage_options'))wp_die(esc_html(self::t('Error')),403);
        check_admin_referer('mgoms_center_settings');
        update_option(self::OPT_MENU_OPEN,empty($_POST['mgoms_menu_open'])?'no':'yes',false);
        update_option(self::OPT_HIDE_OTHERS,empty($_POST['mgoms_hide_others'])?'no':'yes',false);
        update_option(self::OPT_START,empty($_POST['mgoms_start'])?'no':'yes',false);
        // Zapamiętaną listę wersji kasuje tylko zmiana zgody: sam zapis ustawień nie wymusza nowego pobrania z mgoms.pl.
        if(update_option(self::OPT_UPDATES,empty($_POST['mgoms_updates'])?'no':'yes',false))delete_transient(self::CACHE_VERSIONS);
        update_option(self::OPT_MENU_VERSION,empty($_POST['mgoms_menu_version'])?'no':'yes',false);
        $access=isset($_POST['mgoms_access'])?sanitize_key(wp_unslash($_POST['mgoms_access'])):'shop';
        update_option(self::OPT_ACCESS,$access==='admin'?'admin':'shop',false);
        $sec=isset($_POST['mgoms_sekcja'])?sanitize_key(wp_unslash($_POST['mgoms_sekcja'])):'';
        wp_safe_redirect(self::url().'&tab=settings'.(in_array($sec,['dostep','wersje'],true)?'&sekcja='.$sec:'').'&updated=1');
        exit;
    }
    /**
     * Zapis kolejności modułów dla zalogowanego użytkownika (decyzja użytkownika 12.11.2026: „każdy mógł sobie ustawić”).
     * Pozycje z pól liczbowych (działa bez JavaScriptu); tylko identyfikatory zgłoszonych modułów; „Przywróć domyślną” kasuje zapis.
     */
    public static function save_order(){
        if(!current_user_can(self::capability()))wp_die(esc_html(self::t('Error')),403);
        check_admin_referer('mgoms_center_order');
        $user=get_current_user_id();
        $dash=isset($_POST['mgoms_order_for'])&&sanitize_key(wp_unslash($_POST['mgoms_order_for']))==='dash';
        $meta=$dash?self::META_DASH_ORDER:self::META_ORDER;
        if(!empty($_POST['mgoms_order_reset'])){
            delete_user_meta($user,$meta);
        }else{
            $known=array_keys(self::modules(false));
            $pos=isset($_POST['mgoms_order'])&&is_array($_POST['mgoms_order'])?map_deep(wp_unslash($_POST['mgoms_order']),'sanitize_text_field'):[]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- map_deep z sanitize_text_field
            $rank=[];
            foreach($known as $i=>$id)$rank[$id]=[isset($pos[$id])?max(1,(int)$pos[$id]):999,$i];
            uasort($rank,static fn($a,$b)=>$a[0]<=>$b[0]?:$a[1]<=>$b[1]);
            update_user_meta($user,$meta,array_keys($rank));
        }
        wp_safe_redirect(self::url().'&tab=settings&order='.($dash?'dash':'menu').'#mgoms-order-'.($dash?'dash':'menu'));
        exit;
    }
    /** Zapis zgody na sprawdzanie wersji (formularz na pulpicie, nonce i uprawnienia). */
    public static function save_updates(){
        // 1.6.10: zgoda na kontakt z mgoms.pl to decyzja właściciela sklepu, więc zapisuje ją tylko administrator.
        if(!current_user_can('manage_options'))wp_die(esc_html(self::t('Error')),403);
        check_admin_referer('mgoms_center_updates');
        $value=isset($_POST['mgoms_updates'])?sanitize_key(wp_unslash($_POST['mgoms_updates'])):'';
        update_option(self::OPT_UPDATES,$value==='yes'?'yes':'no',false);
        delete_transient(self::CACHE_VERSIONS);
        wp_safe_redirect(self::url());
        exit;
    }
    /**
     * Najnowsze wersje z mgoms.pl: {"mg-importownik":{"2":"2.0.1"},...} (seria główna => wersja).
     * Tylko po zgodzie, najwyżej raz na dobę, bez adresu sklepu w nagłówkach (własny User-Agent).
     */
    private static function latest_versions(){
        if(get_option(self::OPT_UPDATES,'')!=='yes')return [];
        $cached=get_transient(self::CACHE_VERSIONS);
        if(is_array($cached))return $cached;
        $data=[];
        $response=wp_remote_get(self::VERSIONS_URL,['timeout'=>5,'redirection'=>2,'user-agent'=>'MG-OMS-Center/'.self::VERSION,'headers'=>['Accept'=>'application/json']]);
        if(!is_wp_error($response)&&wp_remote_retrieve_response_code($response)===200){
            $json=json_decode((string)wp_remote_retrieve_body($response),true);
            if(is_array($json))foreach($json as $folder=>$series){
                if(!is_string($folder)||!is_array($series))continue;
                foreach($series as $major=>$version)if(is_string($version)&&preg_match('/^\d+\.\d+(?:\.\d+)?$/',$version))$data[sanitize_key($folder)][(string)(int)$major]=$version;
            }
        }
        set_transient(self::CACHE_VERSIONS,$data,$data?DAY_IN_SECONDS:6*HOUR_IN_SECONDS);
        return $data;
    }
    /** Najnowsza wersja modułu: od 1.1.3 wszystkie przyszłe wersje są w cenie licencji (decyzja użytkownika 17.11.2026), więc bez podziału na serie. */
    private static function newer_version($folder,$current,$latest){
        if($folder===''||!preg_match('/^\d+/',(string)$current)||empty($latest[$folder]))return '';
        $best='';
        foreach($latest[$folder] as $version)if(is_string($version)&&($best===''||version_compare($version,$best,'>')))$best=$version;
        return ($best!==''&&version_compare($best,(string)$current,'>'))?$best:'';
    }
    /**
     * Menu MG OMS Center zawsze rozwinięte (decyzja użytkownika 09.11.2026): moduły widać na każdej stronie panelu.
     * Klasa tylko na <li>, nie na linku, więc pozycja nie wygląda na aktywną poza stronami MG.
     * Od 1.0.10 można to wyłączyć w zakładce Ustawienia. Od 1.0.17 domyślnie zwinięte (decyzja użytkownika 12.11.2026,
     * zasada 11 katalogu WordPress.org), a skrypt idzie przez wp_add_inline_script zamiast echo.
     */
    public static function menu_open(){
        if(get_option(self::OPT_MENU_VERSION,'no')==='yes')wp_add_inline_style('admin-menu','#adminmenu .mgoms-menu-version{font-size:11px;opacity:.65;font-weight:400;white-space:nowrap}');
        if(get_option(self::OPT_MENU_OPEN,'no')!=='yes')return;
        wp_add_inline_script('common','document.addEventListener("DOMContentLoaded",function(){var li=document.getElementById("toplevel_page_'.esc_js(self::SLUG).'");if(li){li.classList.remove("wp-not-current-submenu");li.classList.add("wp-has-current-submenu","wp-menu-open");}});');
    }
    /** Moduł sprawdza to przed dodaniem własnego menu: true oznacza, że jego strona trafi pod MG OMS Center. */
    public static function ready(){ return self::$ready; }
    public static function url($page=self::SLUG){ return admin_url('admin.php?page='.$page); }
    /** Uprawnienie do pulpitu: od 1.0.14 można zawęzić do administratora (ustawienie „Kto widzi pulpit”). */
    private static function capability(){
        if(get_option(self::OPT_ACCESS,'shop')==='admin')return 'manage_options';
        return current_user_can('manage_woocommerce')?'manage_woocommerce':'manage_options';
    }
    /** Po zalogowaniu na pulpit MG OMS, gdy włączone i użytkownik szedł do zwykłego Kokpitu (nie do konkretnej strony). */
    public static function login_redirect($to,$requested,$user){
        if(get_option(self::OPT_START,'no')!=='yes'||!($user instanceof WP_User))return $to;
        $cap=get_option(self::OPT_ACCESS,'shop')==='admin'?'manage_options':'manage_woocommerce';
        if(!user_can($user,$cap)&&!user_can($user,'manage_options'))return $to;
        $dash=admin_url();
        $req=(string)$requested;
        if($req!==''&&untrailingslashit($req)!==untrailingslashit($dash)&&untrailingslashit($req)!==untrailingslashit(admin_url('index.php')))return $to;
        return self::url();
    }
    /**
     * Zgłoszone moduły, w kolejności katalogu albo w kolejności ustawionej przez zalogowanego użytkownika (od 1.0.19).
     * Moduł spoza zapisanej kolejności (np. nowo zainstalowany) trafia na koniec. Błędny wpis jednego modułu jest pomijany.
     */
    public static function modules($user_order=true,$which='menu'){
        $out=[];
        try{$modules=apply_filters('mgoms_center_modules',[]);}catch(Throwable $e){$modules=[];}
        foreach(is_array($modules)?$modules:[] as $id=>$m){
            if(!is_string($id)||!is_array($m)||empty($m['name'])||empty($m['page'])||!isset($m['callback'])||!is_callable($m['callback']))continue;
            $out[$id]=$m;
        }
        $order=array_flip(array_keys(self::CATALOG));
        uksort($out,static fn($a,$b)=>($order[$a]??99)<=>($order[$b]??99)?:strcmp($a,$b));
        $mine=[];
        if($user_order&&function_exists('get_current_user_id')&&function_exists('get_user_meta')&&get_current_user_id()){
            // Pulpit ma własną kolejność; dopóki użytkownik jej nie ustawi, karty idą jak menu.
            if($which==='dash')$mine=get_user_meta(get_current_user_id(),self::META_DASH_ORDER,true);
            if(!is_array($mine)||!$mine)$mine=get_user_meta(get_current_user_id(),self::META_ORDER,true);
        }
        if(is_array($mine)&&$mine){
            $rank=array_flip(array_values(array_filter($mine,'is_string')));
            $base=array_flip(array_keys($out));
            uksort($out,static fn($a,$b)=>[$rank[$a]??1000,$base[$a]]<=>[$rank[$b]??1000,$base[$b]]);
        }
        return $out;
    }
    /** Monogram MG wycięty w kwadracie. WordPress sam dopasuje kolor do menu. */
    private static function icon(){
        $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M3 1h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V3a2 2 0 0 1 2-2zM3 14h1.5V8.9L5.9 12h.7l1.4-3.1V14h1.5V6H7.9L6.25 9.6 4.6 6H3zM17 6h-6v8h6V9.6h-3V11h1.5v1.6h-3V7.4H17z"/></svg>';
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
    /** Nazwa w menu bocznym bez „MG ” na początku (ikona MG już tam jest); nazwy wtyczek i tytuły stron bez zmian. */
    private static function menu_label($name){
        $short=preg_replace('/^MG\s+/u','',(string)$name);
        return is_string($short)&&$short!==''?$short:(string)$name;
    }
    public static function menu(){
        global $admin_page_hooks;
        $cap=self::capability();
        add_menu_page('MG OMS Center',self::menu_label('MG OMS Center'),$cap,self::SLUG,[__CLASS__,'page'],self::icon(),56);
        // WordPress liczy prefiks hooków podstron z nazwy w menu; ustawiamy stały „mgoms-center_page_<slug>” (moduły porównują końcówkę „_page_<slug>”).
        $admin_page_hooks[self::SLUG]=self::SLUG; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- stały prefiks hooków stron modułów mimo krótszej nazwy w menu
        add_submenu_page(self::SLUG,self::t('Dashboard - MG OMS Center'),self::t('Dashboard'),$cap,self::SLUG,[__CLASS__,'page']);
        // 1.6.4 (właściciel 28.11.2026: „nie muszą być pracownicy na bocznym”): „Pracownicy i aplikacje” to tylko zakładka pulpitu, bez pozycji w menu bocznym.
        // 1.3.5: numer wersji przy module (opcja administratora), tylko przy modułach rodziny; pozycje innych wtyczek bez zmian.
        $ver=get_option(self::OPT_MENU_VERSION,'no')==='yes';
        foreach(self::modules() as $m){
            $label=esc_html(self::menu_label($m['name']));
            $v=$ver?trim((string)($m['version']??'')):'';
            if($v!=='')$label.=' <span class="mgoms-menu-version">'.esc_html($v).'</span>';
            add_submenu_page(self::SLUG,(string)$m['name'],$label,(string)($m['capability']??$cap),(string)$m['page'],$m['callback']);
        }
    }
    /** Tytuł karty przeglądarki w zakładce „Pracownicy i aplikacje” (zakładka strony Pulpitu). */
    public static function apps_title($title){
        global $plugin_page;
        $tab=isset($_GET['tab'])?sanitize_key(wp_unslash($_GET['tab'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko tytuł karty
        return $plugin_page===self::SLUG&&$tab==='apps'?str_replace(self::t('Dashboard - MG OMS Center'),self::t('Employees and apps - MG OMS Center'),(string)$title):$title;
    }
    /** Samouczek „Pracownicy i aplikacje” (1.6.0): zapamiętanie, że użytkownik go zobaczył (żeby nie startował sam drugi raz). Nic poza tym nie zapisuje. */
    public static function tour_seen(){
        check_ajax_referer('mgoms_center_tour','nonce');
        if(!current_user_can(self::capability()))wp_send_json_error(null,403);
        update_user_meta(get_current_user_id(),'mgoms_center_tour_apps',self::VERSION);
        wp_send_json_success();
    }
    public static function assets($hook){
        if($hook!=='toplevel_page_'.self::SLUG)return;
        $base=plugins_url('',self::$dir.'/center.php');
        wp_enqueue_style('mgoms-center',$base.'/center.css',[],self::VERSION);
        // Wyszukiwarka FAQ jako skrypt dołączony przez WordPress (wymóg katalogu WordPress.org), bez osobnego pliku.
        wp_register_script('mgoms-center',false,[],self::VERSION,true);
        wp_enqueue_script('mgoms-center');
        wp_add_inline_script('mgoms-center','(function(){var q=document.getElementById("mgoms-faq-search");if(!q)return;q.addEventListener("input",function(){var t=q.value.toLowerCase(),n=0;document.querySelectorAll(".mgoms-faq-item").forEach(function(d){var ok=d.textContent.toLowerCase().indexOf(t)>-1;d.hidden=!ok;if(ok)n++;});document.querySelector(".mgoms-faq-empty").hidden=n>0;});})();');
        // 1.0.27: przycisk „Kopiuj” danych instalacji w zakładce O MG OMS (bez wysyłania czegokolwiek).
        wp_add_inline_script('mgoms-center','(function(){document.querySelectorAll("[data-mgoms-copy]").forEach(function(b){b.addEventListener("click",function(){var t=document.getElementById(b.getAttribute("data-mgoms-copy"));if(!t)return;t.select();var done=function(){b.textContent=b.getAttribute("data-done");};if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t.value).then(done,function(){document.execCommand("copy");done();});}else{document.execCommand("copy");done();}});});})();');
        wp_add_inline_script('mgoms-center','(function(){document.querySelectorAll(".mgoms-order-list").forEach(function(l){function num(){l.querySelectorAll("input[type=number]").forEach(function(f,i){f.value=i+1;});}l.addEventListener("click",function(e){var b=e.target.closest("button[data-move]");if(!b)return;var li=b.closest("li"),d=parseInt(b.getAttribute("data-move"),10);if(d<0&&li.previousElementSibling)l.insertBefore(li,li.previousElementSibling);else if(d>0&&li.nextElementSibling)l.insertBefore(li.nextElementSibling,li);num();b.focus();});});})();');
    }
    /** Wtyczki zainstalowane w WordPressie, po nazwie folderu. */
    private static function installed(){
        if(!function_exists('get_plugins')&&defined('ABSPATH')&&is_file(ABSPATH.'wp-admin/includes/plugin.php'))require_once ABSPATH.'wp-admin/includes/plugin.php';
        $out=[];
        foreach(function_exists('get_plugins')?(array)get_plugins():[] as $file=>$data)$out[strtok((string)$file,'/')]=(string)$file;
        return $out;
    }
    /** Kafelek modułu liczony osobno: błąd jednego modułu nie psuje pulpitu. */
    public static function tile($m){
        try{
            $tile=isset($m['tile'])&&is_callable($m['tile'])?call_user_func($m['tile']):[];
            if(!is_array($tile))throw new UnexpectedValueException('The tile returned invalid data.');
        }catch(Throwable $e){
            return ['status'=>'error','text'=>self::t('Module error: could not read its status. Open the module to see the details.'),'facts'=>[],'link'=>self::url((string)$m['page']),'action'=>'','safe'=>true];
        }
        $status=in_array($tile['status']??'',['ok','warning','error','idle'],true)?$tile['status']:'idle';
        $facts=[];
        // Czwarty element (od 1.2.0): moduł oznaczył wartość jako bezpieczną ('kwota' => false), więc widzi ją też telefon bez prawa do kwot.
        foreach(array_slice((array)($tile['facts']??[]),0,4) as $fact)if(is_array($fact)&&count($fact)>=2)$facts[]=[(string)$fact[0],(string)$fact[1],!empty($fact[2]),array_key_exists('kwota',$fact)&&$fact['kwota']===false];
        // 'safe' (od 1.2.0): moduł oznaczył cały kafelek 'kwota' => false, czyli opis nie zawiera kwot (telefon bez prawa do kwot zobaczy opis).
        return ['status'=>$status,'text'=>(string)($tile['text']??''),'facts'=>$facts,'link'=>(string)($tile['link']??self::url((string)$m['page'])),'action'=>is_string($tile['action']??null)?(string)$tile['action']:'','safe'=>array_key_exists('kwota',$tile)&&$tile['kwota']===false];
    }
    /** Kolor akcentowy modułu (stała COLORS); moduł spoza listy dostaje granat rodziny. */
    public static function color($id){
        $c=self::COLORS[$id]??'';
        return preg_match('/^#[0-9A-Fa-f]{6}$/',$c)?$c:'#0E5F86';
    }
    /**
     * 1.3.5 („Propozycja A”, 27.11.2026): aplikacje są w karcie „Aplikacje MG OMS” zakładki Ustawienia; od 1.6.0 w zakładce „Pracownicy i aplikacje”. Dawna zakładka „Aplikacja na telefon”
     * (&tab=mobile, łącznik 1.3.2–1.3.4; MG OMS Mobile 1.0 prowadzi do „Ustawienia → Telefony”) przekierowuje do tej karty.
     */
    public static function old_tabs(){
        $tab=isset($_GET['tab'])?sanitize_key(wp_unslash($_GET['tab'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko przekierowanie starego adresu zakładki
        if(!in_array($tab,['mobile','desktop'],true)||(isset($_SERVER['REQUEST_METHOD'])&&sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))==='post'))return;
        $msg=isset($_GET['mgoms_mobile'])?sanitize_key(wp_unslash($_GET['mgoms_mobile'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko komunikat po przekierowaniu
        wp_safe_redirect(self::url().'&tab=apps'.($msg!==''?'&mgoms_mobile='.rawurlencode($msg):'').'#'.($tab==='desktop'?'mgoms-computers':'mgoms-phones'));
        exit;
    }
    /** Liczba w kafelku bez wartości (0, 0 zł, 0%): szara, żeby nie przyciągała uwagi. */
    private static function is_zero($value){
        return (bool)preg_match('/^\s*0([.,]0+)?\s*(%|zł|szt\.?|pcs|PLN)?\s*$/iu',(string)$value);
    }
    public static function page(){
        if(!current_user_can(self::capability()))return;
        $tab=isset($_GET['tab'])?sanitize_key(wp_unslash($_GET['tab'])):'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko wybór zakładki do wyświetlenia
        if($tab==='mobile'||$tab==='desktop'||($tab==='settings'&&(isset($_POST['mgoms_desktop_action'])||isset($_POST['mgoms_mobile_action']))))$tab='apps'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- tylko wybór zakładki; zapis sprawdza nonce w handle_post()
        if(!isset(self::TABS[$tab])||($tab==='apps'&&!self::mobile()))$tab='dashboard';
        $changelog=self::url().'&tab=changelog';
        // Pulpit: kafelki liczone raz (podsumowanie w nagłówku i karty); błąd jednego modułu nie psuje reszty (tile()).
        $modules=$tab==='dashboard'?self::modules(true,'dash'):[];
        $tiles=[];
        foreach($modules as $id=>$m)$tiles[$id]=self::tile($m);
        $theme=self::theme();
        echo '<div class="wrap mgoms is-tab-'.esc_attr($tab).($theme==='jasny'?'':' is-'.esc_attr($theme)).'"><header class="mgoms-header"><div class="mgoms-brand"><img class="mgoms-logo" src="'.esc_url(plugins_url('logo.webp',self::$dir.'/center.php')).'" alt="" width="64" height="64"><div><p class="mgoms-kicker">'.esc_html(self::t('MG modules dashboard')).'</p><h1>MG OMS Center <a class="mgoms-head-version" href="'.esc_url($changelog).'" title="'.esc_attr(sprintf(self::t('Version %s - see the changelog'),self::VERSION)).'">'.esc_html(self::VERSION).'</a></h1><p class="mgoms-tagline">'.esc_html(self::t('OMS for WordPress - everything under control.')).'</p><p class="mgoms-head-apps"><a href="'.esc_url(self::url().'&tab=apps#mgoms-phones').'"><span aria-hidden="true">📱</span> '.esc_html(self::t('Phone app')).'</a> · <a href="'.esc_url(self::url().'&tab=apps#mgoms-computers').'"><span aria-hidden="true">💻</span> '.esc_html(self::t('Desktop app')).'</a></p></div></div>';
        // 1.3.5 („Propozycja A”): trzy kafelki belki: do wysłania, sprzedaż dziś (z wczoraj), do uwagi. Tylko na pulpicie.
        if($tab==='dashboard')self::head_chips($tiles);
        echo '</header>';
        echo '<nav class="mgoms-nav" aria-label="'.esc_attr(self::t('MG OMS Center tabs')).'">';
        foreach(self::TABS as $key=>$label)if($key!=='apps'||is_file(self::$dir.'/mobile.php'))echo '<a class="'.($key===$tab?'is-active':'').'" href="'.esc_url($key==='dashboard'?self::url():self::url().'&tab='.$key).'"'.($key===$tab?' aria-current="page"':'').'>'.($key==='apps'?'<span aria-hidden="true">👥</span> ':'').esc_html(self::t($label)).'</a>';
        echo self::theme_switch($tab); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- formularz: esc_url, esc_attr, esc_html, wp_nonce_field
        // Komunikaty WordPressa trafiają za ten znacznik: pod pasek zakładek, nie między nagłówek a zakładki.
        echo '</nav><hr class="wp-header-end">';
        if($tab==='apps')self::apps_tab();
        elseif($tab==='settings')self::settings_tab();
        elseif($tab==='faq')self::faq_tab();
        elseif($tab==='changelog')self::changelog_tab();
        elseif($tab==='about')self::about_tab();
        else self::dashboard_tab($modules,$tiles);
        echo '<p class="mgoms-footer">MG OMS Center <a href="'.esc_url($changelog).'">'.esc_html(self::VERSION).'</a> · <a href="'.esc_url(self::SHOP).'" target="_blank" rel="noopener">mgoms.pl</a></p></div>';
    }
    /**
     * Zakładka Pulpit (wzór zaakceptowany przez użytkownika 15.11.2026, `wspolne/wzor-paska/pulpit.html`): karty modułów
     * w ich kolorach, 3 w rzędzie, stan w ramce, liczby w kafelkach, przycisk z działaniem; pozostałe moduły jednym spokojnym
     * wierszem (fundament, zasada 5). Kafelek modułu: 'facts' => [[etykieta, wartość, 'warn'?], ...], opcjonalnie 'action' (napis przycisku).
     */
    private static function dashboard_tab($modules,$tiles){
        $installed=self::installed();
        $newtab='<span class="screen-reader-text">'.esc_html(self::t(' (opens in a new tab)')).'</span>';
        $consent=get_option(self::OPT_UPDATES,'');
        $form_open='<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="mgoms-inline-form"><input type="hidden" name="action" value="mgoms_center_updates">'.wp_nonce_field('mgoms_center_updates','_wpnonce',true,false);
        if($consent===''&&current_user_can('manage_options')){ // 1.6.10: monit o zgodzie widzi i rozstrzyga tylko administrator
            echo '<div class="notice notice-info mgoms-consent"><p><strong>'.esc_html(self::t('Check for new versions of MG modules?')).'</strong> '.esc_html(self::t('Once a day the dashboard downloads the list of the latest version numbers from mgoms.pl. Nothing about your store is sent. You can change this at any time in the Settings tab.')).'</p><p>';
            echo $form_open.'<button class="button button-primary" name="mgoms_updates" value="yes">'.esc_html(self::t('Yes, check')).'</button> <button class="button" name="mgoms_updates" value="no">'.esc_html(self::t('No, thanks')).'</button></form></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $form_open: esc_url i wp_nonce_field
        }
        $latest=self::latest_versions();
        echo '<main class="mgoms-main"><section aria-labelledby="mgoms-mine"><div class="mgoms-section-head"><h2 id="mgoms-mine">'.esc_html(self::t('Your modules')).'</h2></div>';
        if(!$modules)echo '<p class="mgoms-muted">'.esc_html(self::t('You have no MG module enabled yet.')).'</p>';
        echo '<div class="mgoms-cards">';
        $labels=['ok'=>self::t('All good'),'warning'=>self::t('Needs attention'),'error'=>self::t('Error'),'idle'=>self::t('No active tasks')];
        foreach($modules as $id=>$m){
            $tile=$tiles[$id]??self::tile($m);
            $name=(string)$m['name'];
            $short=self::menu_label($name);
            $tagline=isset(self::TAGLINES[$id])?self::t(self::TAGLINES[$id]):'';
            $state=$tile['status']==='warning'?'is-warning':($tile['status']==='error'?'is-error':'is-ok');
            echo '<article class="mgoms-card" id="mgoms-card-'.esc_attr((string)$id).'" style="--mg-c:'.esc_attr(self::color((string)$id)).'" aria-label="'.esc_attr($name).'">';
            echo '<div class="mgoms-card-top"><img class="mgoms-card-logo" src="'.esc_url(plugins_url('logo.webp',self::$dir.'/center.php')).'" alt="" width="52" height="52"><div class="mgoms-card-title">'.($tagline!==''?'<small>'.esc_html($tagline).'</small>':'').'<h3>'.esc_html($short).'</h3></div>'.(!empty($m['version'])?'<span class="mgoms-card-version">'.esc_html((string)$m['version']).'</span>':'').'</div>';
            echo '<div class="mgoms-card-body"><div class="mgoms-card-state '.esc_attr($state).'"><span class="mgoms-card-status">'.esc_html($labels[$tile['status']]).'</span>'.($tile['text']!==''?'<p>'.esc_html($tile['text']).'</p>':'').'</div>';
            $newer=self::newer_version((string)(self::CATALOG[$id]['folder']??''),(string)($m['version']??''),$latest);
            if($newer!=='')echo '<p class="mgoms-update">'.esc_html(sprintf(self::t('New version %s is available.'),$newer)).' <a href="'.esc_url(self::ACCOUNT_URL).'" target="_blank" rel="noopener">'.esc_html(self::t('Download it in My account on mgoms.pl')).wp_kses($newtab,['span'=>['class'=>true]]).'</a></p>';
            if($tile['facts']){
                echo '<dl class="mgoms-kpi">';
                foreach($tile['facts'] as $fact){
                    $cls=!empty($fact[2])?' is-warning':(self::is_zero($fact[1])?' is-zero':'');
                    $long=mb_strlen((string)$fact[1])>8?' is-text':'';
                    echo '<div class="mgoms-k'.esc_attr($cls.$long).'"><dt>'.esc_html($fact[0]).'</dt><dd>'.esc_html($fact[1]).'</dd></div>';
                }
                echo '</dl>';
            }
            $action=$tile['action']!==''?$tile['action']:sprintf(self::t('Open %s'),$short);
            echo '</div><div class="mgoms-card-foot"><a class="mgoms-btn" href="'.esc_url($tile['link']).'">'.esc_html($action).'</a></div></article>';
        }
        echo '</div></section>';
        $others=get_option(self::OPT_HIDE_OTHERS,'no')==='yes'?[]:array_diff_key(self::CATALOG,$modules);
        if($others){
            echo '<section class="mgoms-others" aria-labelledby="mgoms-more"><div class="mgoms-section-head"><h2 id="mgoms-more">'.esc_html(self::t('Other MG modules')).'</h2><p class="mgoms-muted">'.esc_html(self::t('Each module is a separate plugin with a one-time fee per company. Add only the ones you need.')).'</p></div><ul class="mgoms-others-list">';
            foreach($others as $id=>$c){
                $file=$installed[$c['folder']]??'';
                $name=self::t($c['name']);
                echo '<li style="--mg-c:'.esc_attr(self::color((string)$id)).'" title="'.esc_attr(self::t($c['text'])).'"><span class="mgoms-others-name">'.esc_html(self::menu_label($name)).'</span>';
                if($file!=='')echo '<span class="mgoms-badge is-off">'.esc_html(self::t('Disabled')).'</span>';
                elseif($c['state']==='soon')echo '<span class="mgoms-badge is-soon">'.esc_html(self::t('Coming soon')).'</span>';
                else echo '<span class="mgoms-badge">'.esc_html(self::t('Paid add-on')).'</span>';
                if($file!==''&&current_user_can('activate_plugins'))echo '<a class="mgoms-others-link" href="'.esc_url(wp_nonce_url(admin_url('plugins.php?action=activate&plugin='.rawurlencode($file)),'activate-plugin_'.$file)).'">'.esc_html(sprintf(self::t('Enable %s'),$name)).'</a>';
                elseif($file==='')echo '<a class="mgoms-others-link" href="'.esc_url(self::SHOP.'/'.($c['page']??'').(empty($c['page'])?'':'/')).'" target="_blank" rel="noopener">'.esc_html(self::t($c['state']==='soon'?'See what we are planning':'Learn more')).wp_kses($newtab,['span'=>['class'=>true]]).'</a>';
                // „Razem więcej” (1.3.0, decyzja właściciela 20.11.2026): sklep z MG Allegro bez MG Magazyn widzi przy Magazynie, co daje
                // razem z Allegro. Tylko tutaj, na pulpicie (zasada 5), jako informacja: bez przycisku „kup” i bez okien.
                if($id==='magazyn'&&isset($modules['allegro']))self::together_allegro($c['state']==='soon');
                echo '</li>';
            }
            echo '</ul></section>';
        }
        echo '</main>';
    }
    /** Trzy korzyści MG Magazyn dla sklepu z MG Allegro („Razem więcej”). Przy module „wkrótce” opisane jako plan wersji 1.0 (zasada 19). */
    private static function together_allegro($soon){
        echo '<div class="mgoms-others-plus"><strong>'.esc_html(self::t($soon?'Planned with MG Allegro':'Together with MG Allegro')).'</strong><ul>';
        foreach(['Channel icons and the "not on Allegro" filter on the product list, with bulk listing on Allegro after a preview.','Stock reserved for Allegro, so the last item is not sold twice.','Bundles, product locations and a log of every stock change.'] as $t)echo '<li>'.esc_html(self::t($t)).'</li>';
        echo '</ul></div>';
    }
    /**
     * Kafelki belki (1.3.5). Liczby z MGOMS_Center_Mobile::head_stats() (pamięć 5 minut, te same stany sprzedaży co w aplikacji).
     * Kwotę widzi tylko osoba z prawem do raportów WooCommerce (jak zakres „statystyki” w aplikacji); bez prawa sama liczba zamówień.
     * Bez WooCommerce, bez danych albo bez uprawnień: „—”.
     */
    private static function head_chips($tiles){
        $st=self::mobile()?MGOMS_Center_Mobile::head_stats():null;
        $orders=current_user_can('edit_shop_orders');
        $money=current_user_can('view_woocommerce_reports');
        $dash='—';
        echo '<div class="mgoms-summary">';
        // Do wysłania: zamówienia w realizacji; kliknięcie otwiera listę zamówień z tym filtrem (HPOS albo stary zapis).
        $ship=is_array($st)&&$orders?(string)(int)$st['p']:$dash;
        $list=is_array($st)?admin_url(!empty($st['hpos'])?'admin.php?page=wc-orders&status=wc-processing':'edit.php?post_status=wc-processing&post_type=shop_order'):'';
        if($ship!==$dash)echo '<a class="mgoms-chip" href="'.esc_url($list).'"><b>'.esc_html($ship).'</b><span>'.esc_html(self::t('to ship')).'</span></a>';
        else echo '<div class="mgoms-chip"><b>'.esc_html($dash).'</b><span>'.esc_html(self::t('to ship')).'</span></div>';
        // Sprzedaż dziś: kwota (z prawem do kwot) albo liczba zamówień; pod spodem wczoraj.
        $price=static fn($v)=>function_exists('wc_price')?html_entity_decode(wp_strip_all_tags(wc_price($v)),ENT_QUOTES,'UTF-8'):number_format_i18n($v,2);
        if(is_array($st)&&($orders||$money)){
            $big=$money?$price((float)$st['s']):(string)(int)$st['n'];
            $sub=$money?sprintf(self::t('%d orders, yesterday %s'),(int)$st['n'],$price((float)$st['ws'])):sprintf(self::t('yesterday %d'),(int)$st['wn']);
            echo '<div class="mgoms-chip"><b>'.esc_html($big).'</b><span>'.esc_html(self::t($money?'sales today':'orders today')).'</span><small>'.esc_html($sub).'</small></div>';
        }else echo '<div class="mgoms-chip"><b>'.esc_html($dash).'</b><span>'.esc_html(self::t('sales today')).'</span></div>';
        // Do uwagi: jak dotąd; kliknięcie przewija do pierwszej karty, która jej wymaga.
        $first='';
        $attention=0;
        foreach($tiles as $id=>$t)if(!in_array($t['status'],['ok','idle'],true)){$attention++;if($first==='')$first=(string)$id;}
        if($attention)echo '<a class="mgoms-chip is-warning" href="#mgoms-card-'.esc_attr($first).'"><b>'.esc_html((string)$attention).'</b><span>'.esc_html(self::t('need attention')).'</span></a>';
        else echo '<div class="mgoms-chip"><b>0</b><span>'.esc_html(self::t('need attention')).'</span></div>';
        echo '</div>';
    }
    /** Zakładka „Pracownicy i aplikacje” (1.6.0): karta „Aplikacje MG OMS” wyjęta z Ustawień (telefony, komputery, pracownicy, profile, dziennik). */
    private static function apps_tab(){
        echo '<main class="mgoms-main">';
        if(self::mobile()){
            self::desktop();
            MGOMS_Center_Mobile::apps_card();
        }
        echo '</main>';
    }
    /** Ikony SVG zakładek pulpitu (1.7.0): jedna kreska, kolor z tekstu (icon() to ikona menu WordPressa). */
    public static function svg($name,$size=18){
        $p=[
            'menu'=>'<path d="M4 6h16M4 12h16M4 18h10"/>',
            'order'=>'<path d="M8 6h13M8 12h13M8 18h13"/><path d="m3 5 1.5-1.5L6 5M4.5 3.5V9M3 18l1.5 1.5L6 18M4.5 20.5V15"/>',
            'shield'=>'<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/>',
            'refresh'=>'<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
            'key'=>'<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M17 6l3 3M14 9l2 2"/>',
            'download'=>'<path d="M12 3v12M7 10l5 5 5-5"/><path d="M5 21h14"/>',
            'people'=>'<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.5a6.5 6.5 0 0 1 3.5 5.5"/>',
            'person'=>'<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/>',
            'sidebar'=>'<rect x="3" y="3" width="7" height="18" rx="2"/><path d="M14 7h7M14 12h7M14 17h4"/>',
            'grid'=>'<rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="3" width="8" height="8" rx="2"/><rect x="3" y="13" width="8" height="8" rx="2"/><rect x="13" y="13" width="8" height="8" rx="2"/>',
            'computer'=>'<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
            'phone'=>'<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18h2"/>',
            'clock'=>'<path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/>',
            'check'=>'<path d="m5 12 5 5 9-10"/>',
            'card'=>'<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M7 14h4"/>',
            'lock'=>'<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
            'off'=>'<circle cx="12" cy="12" r="9"/><path d="m5.6 5.6 12.8 12.8"/>',
            'search'=>'<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
            'plus'=>'<path d="M12 5v14M5 12h14"/>',
        ][$name]??'';
        return '<svg aria-hidden="true" width="'.(int)$size.'" height="'.(int)$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'.$p.'</svg>';
    }
    /** Pozycja menu sekcji (1.7.0, wzór makiet MG Allegro): ikona, nazwa, stan po prawej. */
    public static function side_item($href,$icon,$label,$state='',$state_class='',$on=false,$attrs=''){
        return '<a class="mgoms-side-item'.($on?' is-on':'').'" href="'.esc_url($href).'"'.($on?' aria-current="page"':'').$attrs.'><span class="mgoms-side-ico">'.self::svg($icon).'</span><span class="mgoms-side-label">'.esc_html($label).'</span>'.($state!==''?'<span class="mgoms-side-state'.($state_class!==''?' '.esc_attr($state_class):'').'">'.esc_html($state).'</span>':'').'</a>';
    }
    /** Nagłówek sekcji (1.7.0): ikona w kolorze, tytuł, jedno zdanie. */
    public static function section_head($icon,$title,$text,$actions=''){
        return '<div class="mgoms-sec-head"><span class="mgoms-sec-ico">'.self::svg($icon,22).'</span><div class="mgoms-sec-txt"><h2>'.esc_html($title).'</h2><p>'.esc_html($text).'</p></div>'.($actions!==''?'<div class="mgoms-sec-act">'.$actions.'</div>':'').'</div>';
    }
    /** Przełącznik (1.7.0): zwykłe pole wyboru z wyglądem suwaka; bez JavaScriptu działa tak samo. */
    private static function switch_row($name,$on,$icon,$label,$help,$admin){
        return '<label class="mgoms-sw-row'.($admin?'':' is-locked').'"><span class="mgoms-sw-ico">'.self::svg($icon).'</span><span class="mgoms-sw-txt"><b>'.esc_html(self::t($label)).'</b><span>'.esc_html(self::t($help)).($admin?'':' '.esc_html(self::t('Only an administrator can change this setting.'))).'</span></span><input type="checkbox" class="mgoms-sw" name="'.esc_attr($name).'" value="1"'.checked($on,true,false).disabled(!$admin,true,false).'></label>';
    }
    /** Liczba zapisanych kluczy AI (stan w menu sekcji). */
    private static function ai_count(){
        $n=0;
        foreach(array_keys(self::AI_PROVIDERS) as $provider)if((string)get_option(self::OPT_AI.$provider,'')!=='')$n++;
        return $n;
    }
    /** Sekcje zakładki Ustawienia (1.7.0). */
    private static function settings_sections(){
        $out=['menu'=>['menu','Menu and dashboard','Appearance'],'kolejnosc'=>['order','Order of modules','Appearance'],'dostep'=>['shield','Access to the dashboard','Security'],'wersje'=>['refresh','New versions','Connections']];
        if(current_user_can('manage_options'))$out['ai']=['key','AI key','Connections'];
        $out['kopia']=['download','Settings backup','Tools'];
        return $out;
    }
    /**
     * Zakładka Ustawienia (1.7.0, makieta zaakceptowana przez właściciela 05.12.2026, notatki `makieta-ustawienia-pulpitu/`):
     * menu sekcji z lewej, jedna sekcja po prawej, karty z przełącznikami i belka „Zapisz zmiany”. Wszystkie pola formularza ustawień
     * są w jednym formularzu (sekcje Menu, Dostęp, Nowe wersje to jego części), więc zapis zawsze zapisuje całość jak dotąd.
     */
    private static function settings_tab(){
        $admin=current_user_can('manage_options');
        $secs=self::settings_sections();
        $sec=isset($_GET['sekcja'])?sanitize_key(wp_unslash($_GET['sekcja'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko wybór sekcji do wyświetlenia
        if($sec===''&&isset($_GET['ai']))$sec='ai'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- powrót po zapisie klucza AI
        if($sec===''&&isset($_GET['order']))$sec='kolejnosc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- powrót po zapisie kolejności
        if(!isset($secs[$sec]))$sec='menu';
        $form=in_array($sec,['menu','dostep','wersje'],true);
        $base=self::url().'&tab=settings';
        $upd=get_option(self::OPT_UPDATES,'');
        $access=get_option(self::OPT_ACCESS,'shop');
        $mods=count(self::modules());
        echo '<div class="mgoms-lay"><aside class="mgoms-side" aria-label="'.esc_attr(self::t('Settings sections')).'">';
        echo '<div class="mgoms-side-top"><span class="mgoms-side-badge">MG</span><div><b>'.esc_html(sprintf(self::t('%d MG modules'),$mods)).'</b><span>'.esc_html(sprintf(self::t('dashboard %s'),self::VERSION)).'</span></div></div>';
        $states=['menu'=>[get_option(self::OPT_MENU_OPEN,'no')==='yes'||get_option(self::OPT_START,'no')==='yes'?'✓':'',''],'kolejnosc'=>[self::t('yours'),''],'dostep'=>[self::t($access==='admin'?'admin':'admin + manager'),''],'wersje'=>[self::t($upd==='yes'?'on':'off'),$upd==='yes'?'is-ok':''],'ai'=>[self::ai_count()?sprintf(self::t('%d key'),self::ai_count()):'',self::ai_count()?'is-ok':''],'kopia'=>[(string)count(self::backup_modules()),'']];
        $group='';
        foreach($secs as $k=>[$ico,$label,$grp]){
            if($grp!==$group){$group=$grp;echo '<p class="mgoms-side-group">'.esc_html(self::t($grp)).'</p>';}
            echo self::side_item($base.'&sekcja='.$k,$ico,self::t($label),$states[$k][0]??'',($states[$k][1]??'')!==''?$states[$k][1]:($k==='menu'&&($states[$k][0]??'')!==''?'is-ok':''),$k===$sec); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- side_item escapuje wszystkie części
        }
        if(self::mobile())echo self::side_item(self::url().'&tab=apps','people',self::t('Employees and apps'),'→'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- side_item escapuje wszystkie części
        echo '</aside><main class="mgoms-main mgoms-body">';
        if(isset($_GET['updated']))echo '<div class="notice notice-success is-dismissible"><p>'.esc_html(self::t('Settings saved.')).'</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko komunikat po przekierowaniu z zapisu
        [$ico,$label]=$secs[$sec];
        $lead=['menu'=>'How MG OMS Center looks in the WordPress panel. The settings apply to everyone in this store.','kolejnosc'=>'Only for your account: other users keep their own order. The Dashboard always stays at the top.','dostep'=>'Who sees the MG OMS Center menu and dashboard. Each module keeps its own permissions.','wersje'=>'The only contact with mgoms.pl: the list of the latest version numbers, with your consent.','ai'=>'Enter the key once and every MG module with AI uses it. A module can still have its own key, which then takes priority.','kopia'=>'One click downloads the settings of every MG module. Each file is restored in its own module, always with a preview and undo.'][$sec];
        echo self::section_head($ico,self::t($label),self::t($lead)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- section_head escapuje tekst, ikona to stały SVG
        if($form){
            // Jeden formularz ze wszystkimi polami: sekcje pokazują swoje karty, pozostałe pola idą ukryte (zapis całości jak dotąd).
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="mgoms-set-form" data-mgoms-set><input type="hidden" name="action" value="mgoms_center_settings"><input type="hidden" name="mgoms_sekcja" value="'.esc_attr($sec).'">';
            wp_nonce_field('mgoms_center_settings');
            $show=static fn($s)=>$s===$sec;
            echo '<div class="mgoms-cards2"'.($show('menu')?'':' hidden').'>';
            echo '<section class="mgoms-box"><h3 class="mgoms-box-head"><span class="mgoms-box-ico is-teal">'.self::svg('sidebar',17).'</span>'.esc_html(self::t('Side menu')).'<small>'.esc_html(self::t('left side of the panel')).'</small></h3><div class="mgoms-box-body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ikona to stały SVG
            echo self::switch_row('mgoms_menu_open',get_option(self::OPT_MENU_OPEN,'no')==='yes','menu','Keep the MG OMS Center menu expanded','The list of MG modules in the side menu is visible on every admin page. When off, it opens like other WordPress menus.',$admin); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- switch_row escapuje
            echo self::switch_row('mgoms_menu_version',get_option(self::OPT_MENU_VERSION,'no')==='yes','order','Show the version number next to modules in the menu','In the side menu each MG module shows the version of the installed plugin, for example "Magazyn 1.0.0". The setting applies to everyone in this store.',$admin); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- switch_row escapuje
            echo '<a class="mgoms-box-link" href="'.esc_url($base.'&sekcja=kolejnosc').'">'.esc_html(self::t('Order of modules')).' →</a></div></section>';
            echo '<section class="mgoms-box"><h3 class="mgoms-box-head"><span class="mgoms-box-ico is-red">'.self::svg('grid',17).'</span>'.esc_html(self::t('Dashboard')).'<small>'.esc_html(self::t('module cards')).'</small></h3><div class="mgoms-box-body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ikona to stały SVG
            echo self::switch_row('mgoms_start',get_option(self::OPT_START,'no')==='yes','grid','Open the MG OMS dashboard after logging in','After logging in you land on the MG OMS dashboard instead of the WordPress Dashboard. Links to a specific page still open that page.',$admin); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- switch_row escapuje
            echo self::switch_row('mgoms_hide_others',get_option(self::OPT_HIDE_OTHERS,'no')==='yes','off','Hide MG modules you do not have','The dashboard and the FAQ show only your modules, without cards and links to other MG modules. Useful for agencies preparing a store for a client.',$admin); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- switch_row escapuje
            echo '<p class="mgoms-box-note">'.esc_html(self::t('Light or dark look: the switch next to the tabs, saved for you only.')).'</p></div></section></div>';
            echo '<div class="mgoms-cards2"'.($show('dostep')?'':' hidden').'><section class="mgoms-box is-wide"><h3 class="mgoms-box-head"><span class="mgoms-box-ico is-vio">'.self::svg('shield',17).'</span>'.esc_html(self::t('Who can see the dashboard')).'<small>'.esc_html(self::t('only an administrator changes it')).'</small></h3><div class="mgoms-box-body"><fieldset class="mgoms-seg"><legend class="screen-reader-text">'.esc_html(self::t('Who can see the dashboard')).'</legend>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ikona to stały SVG
            foreach(['shop'=>'Administrators and shop managers','admin'=>'Administrators only'] as $value=>$label2)echo '<label><input type="radio" name="mgoms_access" value="'.esc_attr($value).'"'.checked($access,$value,false).disabled(!$admin,true,false).'><span>'.esc_html(self::t($label2)).'</span></label>';
            echo '</fieldset><p class="mgoms-box-note">'.esc_html(self::t('Applies to the MG OMS Center menu and the dashboard. Each module keeps its own permissions.')).($admin?'':' '.esc_html(self::t('Only an administrator can change this setting.'))).' '.esc_html(self::t('Phones and computers added by a shop manager wait while access is for administrators only.')).'</p></div></section></div>';
            echo '<div class="mgoms-cards2"'.($show('wersje')?'':' hidden').'><section class="mgoms-box is-wide"><h3 class="mgoms-box-head"><span class="mgoms-box-ico is-ok">'.self::svg('refresh',17).'</span>'.esc_html(self::t('New versions of modules')).'<small>mgoms.pl</small></h3><div class="mgoms-box-body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ikona to stały SVG
            echo self::switch_row('mgoms_updates',$upd==='yes','refresh','Check for new versions of MG modules','Once a day the dashboard downloads the list of the latest version numbers from mgoms.pl and shows a newer version next to the module. Nothing about your store is sent.',$admin); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- switch_row escapuje
            echo '</div></section></div>';
            if($admin&&wp_script_is('mgoms-center','enqueued'))wp_add_inline_script('mgoms-center','(function(){var f=document.querySelector("[data-mgoms-set]");if(!f)return;var bar=f.querySelector("[data-mgoms-savebar]"),t=bar&&bar.querySelector(".mgoms-savebar-txt");if(!t)return;function st(e){return e.type==="checkbox"||e.type==="radio"?e.checked:e.value;}var els=[].slice.call(f.querySelectorAll("input[name^=mgoms_]:not([type=hidden])")),init=els.map(st);function upd(){var n=0;els.forEach(function(e,i){if(st(e)!==init[i]&&(e.type!=="radio"||e.checked))n++;});bar.classList.toggle("is-dirty",n>0);t.textContent=n?t.getAttribute("data-some").replace("%d",n):t.getAttribute("data-none");}f.addEventListener("change",upd);f.addEventListener("reset",function(){setTimeout(upd,0);});})();');
            if($admin)echo '<div class="mgoms-savebar" data-mgoms-savebar><button class="button button-primary">'.esc_html(self::t('Save settings')).'</button><span class="mgoms-savebar-txt" data-none="'.esc_attr(self::t('No unsaved changes')).'" data-some="'.esc_attr(self::t('Unsaved changes: %d')).'">'.esc_html(self::t('No unsaved changes')).'</span><button type="reset" class="button mgoms-savebar-undo">'.esc_html(self::t('Undo changes')).'</button></div>';
            echo '</form>';
        }
        elseif($sec==='kolejnosc'){echo '<div class="mgoms-cards2">';self::order_panel('menu');self::order_panel('dash');echo '</div>';}
        elseif($sec==='ai')self::ai_panel();
        else self::backup_panel();
        // 1.6.0: karta „Aplikacje MG OMS” (telefony, komputery, pracownicy) ma własną zakładkę „Pracownicy i aplikacje”.
        // Stare odnośniki (Ustawienia#mgoms-phones itd., sprzed 1.6.0): kotwica nie dociera do serwera, więc przenosi skrypt.
        if(wp_script_is('mgoms-center','enqueued'))wp_add_inline_script('mgoms-center','(function(){var h=(location.hash||"").slice(1);if(["mgoms-phones","mgoms-computers","mgoms-apps","mgoms-accounts","mgoms-apps-log","mgoms-accounts-log"].indexOf(h)>-1)location.replace('.wp_json_encode(self::url().'&tab=apps').'+"#"+h);})();');
        if(self::mobile())echo '<a class="mgoms-box mgoms-apps-moved" href="'.esc_url(self::url().'&tab=apps').'"><span class="mgoms-box-ico is-teal">'.self::svg('people',18).'</span><b>'.esc_html(self::t('Phones, computers and employee accounts are in the tab')).' '.esc_html(self::t('Employees and apps')).'</b><span class="mgoms-go">→</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ikona to stały SVG
        echo '</main></div>';
    }
    /**
     * Zadania wszystkich modułów dla MG Agenta (umowa zadań, wersja 1, od łącznika 1.0.21).
     * Moduł zgłasza je w swoim wpisie `mgoms_center_modules`: 'umowa'=>1, 'tasks'=>callable zwracające listę opisów zadań.
     * Funkcja `tasks` jest wołana dopiero tutaj (nie przy każdym wejściu do panelu). Błąd jednego modułu nie psuje reszty.
     * Pomijane są: moduły bez `umowa` albo z nowszą wersją umowy, zadania z błędnym opisem i powtórzone identyfikatory.
     * Zwraca [id zadania => opis zadania + 'modul' => klucz modułu].
     */
    public static function tasks(){
        if(is_array(self::$tasks_cache))return self::$tasks_cache;
        $out=[];
        foreach(self::modules(false) as $module=>$m){
            if(!isset($m['tasks'])||!is_callable($m['tasks']))continue;
            $umowa=(int)($m['umowa']??0);
            if($umowa<1||$umowa>self::UMOWA)continue;
            try{$list=call_user_func($m['tasks']);}catch(Throwable $e){self::task_log('tasks:'.$module,$e);continue;}
            foreach(is_array($list)?$list:[] as $task){
                $task=self::task_normalize($task);
                if($task===null||isset($out[$task['id']]))continue;
                $task['modul']=(string)$module;
                $out[$task['id']]=$task;
            }
        }
        ksort($out);
        self::$tasks_cache=$out;
        return $out;
    }
    /** Czyści pamięć zadań tego żądania (np. po zmianie listy modułów w testach). */
    public static function tasks_reset(){ self::$tasks_cache=null; }
    /** Przy WP_DEBUG zapisuje wyjątek modułu w error_log, żeby czat modułu umiał go znaleźć. */
    private static function task_log($where,$e){
        if(defined('WP_DEBUG')&&WP_DEBUG)error_log('MG OMS Center, zadanie '.$where.': '.get_class($e).': '.$e->getMessage().' w '.$e->getFile().':'.$e->getLine()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG, do znalezienia błędu modułu
    }
    /** Jedno zadanie po identyfikatorze albo null. */
    public static function task($id){
        $all=self::tasks();
        return $all[(string)$id]??null;
    }
    /** Sprawdza opis zadania z modułu; null, gdy niepoprawny. */
    private static function task_normalize($t){
        if(!is_array($t))return null;
        $id=(string)($t['id']??'');
        if(!preg_match('/^[a-z0-9-]+\.[a-z0-9_]+$/',$id))return null;
        $rodzaj=(string)($t['rodzaj']??'');
        if(!in_array($rodzaj,['odczyt','zapis'],true))return null;
        if($rodzaj==='odczyt'&&!(isset($t['odczyt'])&&is_callable($t['odczyt'])))return null;
        if($rodzaj==='zapis'){
            if(!(isset($t['zapisz'])&&is_callable($t['zapisz'])))return null;
            $ma_podglad=(isset($t['podglad'])&&is_callable($t['podglad']))||(isset($t['podglad_przez'])&&is_string($t['podglad_przez'])&&$t['podglad_przez']!=='');
            if(!$ma_podglad)return null; // zapis zawsze z podglądem (umowa, pkt 4-5)
            if(!(isset($t['cofnij'])&&is_callable($t['cofnij']))&&empty($t['bez_cofniecia']))return null; // albo cofnięcie, albo powód, dlaczego się nie da
        }
        $poziom=(int)($t['poziom']??1);
        $t['id']=$id;
        $t['nazwa']=(string)($t['nazwa']??$id);
        $t['opis']=(string)($t['opis']??'');
        $t['poziom']=$poziom<1?1:($poziom>4?4:$poziom);
        $t['uprawnienie']=(string)($t['uprawnienie']??'manage_woocommerce');
        // Wynik zawiera dane osobowe (imiona, e-maile, adresy, NIP): Agent zakrywa je przed wysłaniem do firmy AI (RODO, decyzja użytkownika 13.11.2026).
        $t['dane_osobowe']=!empty($t['dane_osobowe']);
        $params=[];
        foreach((array)($t['parametry']??[]) as $p){
            if(!is_array($p)||empty($p['nazwa'])||!in_array($p['typ']??'',self::TASK_TYPES,true))return null;
            if(!preg_match('/^[a-z0-9_]+$/',(string)$p['nazwa']))return null;
            if(in_array((string)$p['nazwa'],self::TASK_RESERVED,true))return null; // nazwa zastrzeżona dla łącznika
            if($p['typ']==='wybor'&&(empty($p['dozwolone'])||!is_array($p['dozwolone'])))return null; // wybór zawsze z listy
            $params[(string)$p['nazwa']]=$p;
        }
        $t['parametry']=$params;
        if(isset($t['podglad_przez'])&&is_string($t['podglad_przez'])&&$t['podglad_przez']!==''){
            $pp=$t['podglad_przez'];
            if(!preg_match('/^[a-z0-9_]+$/',$pp)||isset($params[$pp])||in_array($pp,self::TASK_RESERVED,true))return null; // „na próbę” nie może udawać parametru
        }
        return $t;
    }
    /**
     * Sprawdza parametry według opisu zadania (umowa, pkt 8): typ, wymagane, dozwolone wartości, zakres.
     * Zwraca oczyszczone parametry (tylko opisane, z wartościami domyślnymi) albo WP_Error `zle_parametry`.
     * Moduł i tak sprawdza je jeszcze raz u siebie.
     */
    public static function task_params($task,$params){
        $task=is_array($task)&&isset($task['parametry'])?$task:self::task((string)$task);
        if(!$task)return self::task_error('nie_znaleziono',self::t('There is no such task.'));
        $params=is_array($params)?$params:[];
        $clean=[];$bledy=[];
        foreach($task['parametry'] as $name=>$p){
            $has=array_key_exists($name,$params)&&$params[$name]!==''&&$params[$name]!==null&&$params[$name]!==[];
            if(!$has){
                if(array_key_exists('domyslna',$p))$clean[$name]=$p['domyslna'];
                elseif(!empty($p['wymagane']))$bledy[]=sprintf(self::t('Missing value: %s.'),$name);
                continue;
            }
            $v=$params[$name];
            switch($p['typ']){
                case 'liczba':case 'kwota':case 'procent':
                    if(is_string($v))$v=str_replace([' ',','],['','.'],$v);
                    if(!is_numeric($v)||!is_finite((float)$v)||abs((float)$v)>=9.0E15){$bledy[]=sprintf(self::t('%s must be a number.'),$name);continue 2;} // 1.5.0: bez INF, NAN i liczb poza zakresem
                    $v=$p['typ']==='liczba'&&floor((float)$v)==(float)$v?(int)$v:round((float)$v,$p['typ']==='kwota'?2:4);
                    if($p['typ']==='kwota'&&$v<0&&!isset($p['min'])){$bledy[]=sprintf(self::t('%s cannot be negative.'),$name);continue 2;}
                    break;
                case 'tekst':
                    if(!is_scalar($v)){$bledy[]=sprintf(self::t('%s must be text.'),$name);continue 2;}
                    $v=sanitize_text_field((string)$v);
                    $max=(int)($p['max_dlugosc']??1000);
                    if(mb_strlen($v)>$max){$bledy[]=sprintf(self::t('%s is too long.'),$name);continue 2;}
                    break;
                case 'tak_nie':
                    $b=is_bool($v)?$v:(in_array(strtolower((string)$v),['1','tak','true','yes'],true)?true:(in_array(strtolower((string)$v),['0','nie','false','no'],true)?false:null));
                    if($b===null){$bledy[]=sprintf(self::t('%s must be yes or no.'),$name);continue 2;}
                    $v=$b;
                    break;
                case 'wybor':
                    $v=is_scalar($v)?(string)$v:'';
                    break;
                case 'lista_id':
                    $list=is_array($v)?$v:explode(',',(string)$v);
                    $ids=[];
                    foreach($list as $x){$x=trim((string)$x);if(!ctype_digit($x)||(int)$x<1){$bledy[]=sprintf(self::t('%s must be a list of IDs.'),$name);continue 3;}$ids[(int)$x]=(int)$x;}
                    $max=(int)($p['max']??500);
                    if(count($ids)>$max){$bledy[]=sprintf(self::t('%1$s: at most %2$d items.'),$name,$max);continue 2;}
                    $v=array_values($ids);
                    break;
                case 'data':
                    $v=trim((string)$v);
                    $dt=DateTime::createFromFormat('!Y-m-d',$v)?:DateTime::createFromFormat('Y-m-d H:i',$v);
                    if(!$dt||($dt->format('Y-m-d')!==$v&&$dt->format('Y-m-d H:i')!==$v)){$bledy[]=sprintf(self::t('%s must be a date (YYYY-MM-DD).'),$name);continue 2;}
                    break;
            }
            $dozwolone=isset($p['dozwolone'])&&is_array($p['dozwolone'])?($p['typ']==='wybor'?array_map('strval',$p['dozwolone']):$p['dozwolone']):null;
            if($dozwolone!==null&&!in_array($v,$dozwolone,true)){$bledy[]=sprintf(self::t('%s has a value that is not allowed.'),$name);continue;}
            if(in_array($p['typ'],['liczba','kwota','procent'],true)){
                if(isset($p['min'])&&$v<$p['min']){$bledy[]=sprintf(self::t('%1$s cannot be lower than %2$s.'),$name,$p['min']);continue;}
                if(isset($p['max'])&&$v>$p['max']){$bledy[]=sprintf(self::t('%1$s cannot be higher than %2$s.'),$name,$p['max']);continue;}
            }
            $clean[$name]=$v;
        }
        return $bledy?self::task_error('zle_parametry',implode(' ',$bledy),['bledy'=>$bledy]):$clean;
    }
    /**
     * Wywołuje jeden krok zadania: 'odczyt', 'podglad', 'zapisz', 'cofnij' albo 'stan' (umowa, pkt 3-5 i 7-8).
     * Krok 'stan' (gdy zadanie ma `stan`) dostaje ['zadanie'=>…, 'operacja'=>…] i zwraca postęp pracy w tle.
     * Każda funkcja modułu dostaje jedną tablicę: oczyszczone parametry oraz 'operacja' (numer operacji Agenta),
     * przy zapisie 'wiersze' (decyzje klienta z podglądu), przy cofnięciu 'cofnij' (to, co zwrócił zapis) i 'na_probe'.
     * Przy `podglad_przez` podgląd woła funkcję `zapisz` z tym parametrem ustawionym na true.
     * Zwraca wynik modułu albo WP_Error ze wspólnym kodem; wyjątek modułu staje się błędem `blad`.
     */
    public static function run_task($id,$krok,$params=[],$extra=[]){
        $task=self::task((string)$id);
        if(!$task)return self::task_error('nie_znaleziono',self::t('There is no such task.'));
        if(!function_exists('current_user_can')||!current_user_can($task['uprawnienie']))return self::task_error('brak_uprawnien',self::t('You do not have permission to do this.'));
        $krok=(string)$krok;
        $dozwolone=$task['rodzaj']==='odczyt'?['odczyt']:['podglad','zapisz','cofnij'];
        if(isset($task['stan'])&&is_callable($task['stan']))$dozwolone[]='stan'; // postęp pracy w tle (umowa, pkt 3 i 5)
        if(!in_array($krok,$dozwolone,true))return self::task_error('zle_parametry',self::t('This step does not exist for this task.'));
        $extra=is_array($extra)?$extra:[];
        $args=[];
        if($krok!=='cofnij'&&$krok!=='stan'){
            $args=self::task_params($task,$params);
            if(is_wp_error($args))return $args;
        }
        $args['operacja']=isset($extra['operacja'])?sanitize_key((string)$extra['operacja']):'';
        if($krok==='stan')$args['zadanie']=$extra['zadanie']??null;
        if($krok==='zapisz')$args['wiersze']=is_array($extra['wiersze']??null)?$extra['wiersze']:[];
        if($krok==='cofnij'){
            if(empty($task['cofnij'])||!is_callable($task['cofnij']))return self::task_error('niedostepne',(string)($task['bez_cofniecia']??self::t('This change cannot be undone.')));
            $args['cofnij']=$extra['cofnij']??null;
            $args['na_probe']=!empty($extra['na_probe']);
        }
        $fn=$krok==='odczyt'?$task['odczyt']:($krok==='zapisz'?$task['zapisz']:($krok==='cofnij'?$task['cofnij']:($krok==='stan'?$task['stan']:null)));
        if($krok==='podglad'){
            if(isset($task['podglad'])&&is_callable($task['podglad']))$fn=$task['podglad'];
            else{$fn=$task['zapisz'];$args[(string)$task['podglad_przez']]=true;}
        }
        try{$wynik=call_user_func($fn,$args);}catch(Throwable $e){self::task_log($task['id'].':'.$krok,$e);return self::task_error('blad',self::t('The module reported an error. Open the module to see the details.'));}
        if(is_wp_error($wynik)){
            $code=(string)$wynik->get_error_code();
            return in_array($code,self::TASK_ERRORS,true)?$wynik:self::task_error('blad',$wynik->get_error_message()?:self::t('The module reported an error. Open the module to see the details.'));
        }
        return $wynik;
    }
    /** WP_Error ze wspólnym kodem zadań (nieznany kod zamienia na `blad`). */
    public static function task_error($code,$message,$data=null){
        $code=in_array((string)$code,self::TASK_ERRORS,true)?(string)$code:'blad';
        return new WP_Error($code,(string)$message,$data);
    }
    /**
     * Klucz AI dla modułów MG: 'openai', 'anthropic', 'google' (Gemini, od 1.0.25) albo 'local'; '' gdy brak albo nie da się odczytać.
     * Tylko po stronie serwera: moduł woła to przy zapytaniu do AI, nigdy nie wypisuje klucza w HTML, JS ani REST.
     * Moduł sprawdza method_exists('MGOMS_Center','ai_key'); bez łącznika używa własnego klucza.
     */
    public static function ai_key($provider){
        $provider=sanitize_key((string)$provider);
        if(!isset(self::AI_PROVIDERS[$provider]))return '';
        $stored=(string)get_option(self::OPT_AI.$provider,'');
        return $stored===''?'':self::ai_decrypt($stored);
    }
    /** Czy w pulpicie jest zapisany (i czytelny) klucz danego dostawcy; do panelu modułu: „klucz z pulpitu MG OMS”. */
    public static function ai_key_set($provider){ return self::ai_key($provider)!==''; }
    /** Adres i model własnego serwera zgodnego z OpenAI (bez klucza). */
    public static function ai_local(){
        return ['url'=>(string)get_option(self::OPT_AI.'local_url',''),'model'=>(string)get_option(self::OPT_AI.'local_model','')];
    }
    /** Zapis klucza AI dostawcy (szyfrowany); przeniesienie starych kluczy w compat.php. Pusty tekst kasuje klucz. */
    public static function ai_set($provider,$plain){
        $provider=sanitize_key((string)$provider);
        if(!isset(self::AI_PROVIDERS[$provider]))return false;
        if((string)$plain===''){delete_option(self::OPT_AI.$provider);return true;}
        $enc=self::ai_encrypt((string)$plain);
        return $enc!==''&&update_option(self::OPT_AI.$provider,$enc,false);
    }
    /** Klucz szyfru z soli WordPressa, z własnym kontekstem łącznika (inny niż w modułach). */
    private static function ai_cipher_key(){ return hash('sha256',wp_salt('auth').'|mgoms-center-ai',true); }
    private static function ai_can_encrypt(){ return function_exists('openssl_encrypt')&&in_array('aes-256-gcm',array_map('strtolower',(array)openssl_get_cipher_methods()),true); }
    /** AES-256-GCM: base64(iv 12 B . tag 16 B . szyfrogram), AAD 'mgoms-center'. */
    private static function ai_encrypt($plain){
        if(!self::ai_can_encrypt())return '';
        $iv=random_bytes(12);
        $tag='';
        $cipher=openssl_encrypt((string)$plain,'aes-256-gcm',self::ai_cipher_key(),OPENSSL_RAW_DATA,$iv,$tag,'mgoms-center',16);
        return $cipher===false?'':base64_encode($iv.$tag.$cipher);
    }
    private static function ai_decrypt($stored){
        if(!self::ai_can_encrypt())return '';
        $raw=base64_decode((string)$stored,true);
        if(!is_string($raw)||strlen($raw)<29)return '';
        $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',self::ai_cipher_key(),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'mgoms-center');
        return is_string($plain)?$plain:'';
    }
    /** Ostatnie 4 znaki zapisanego klucza do podpowiedzi w panelu (sam klucz nigdy nie wraca do przeglądarki). */
    private static function ai_hint($provider){
        $key=self::ai_key($provider);
        return $key===''?'':'…'.substr($key,-4);
    }
    /** Zapis kluczy AI: tylko administrator, nonce, walidacja jak w MG Importowniku; puste pole zostawia zapisany klucz. */
    public static function save_ai(){
        if(!current_user_can('manage_options'))wp_die(esc_html(self::t('Error')),403);
        check_admin_referer('mgoms_center_ai');
        $errors=[];
        $patterns=['openai'=>'/^sk-(?!ant-)[a-zA-Z0-9_-]{10,1000}$/','anthropic'=>'/^sk-ant-[a-zA-Z0-9_-]{10,1000}$/','google'=>'/^AIza[a-zA-Z0-9_-]{20,1000}$/','local'=>'/^[\x21-\x7e]{1,1000}$/'];
        foreach(array_keys(self::AI_PROVIDERS) as $provider){
            if(!empty($_POST['mgoms_ai_delete'][$provider])){delete_option(self::OPT_AI.$provider);continue;}
            $value=isset($_POST['mgoms_ai'][$provider])?trim(sanitize_text_field(wp_unslash($_POST['mgoms_ai'][$provider]))):'';
            if($value==='')continue;
            if(!preg_match($patterns[$provider],$value)){$errors[]=$provider;continue;}
            $enc=self::ai_encrypt($value);
            if($enc===''){$errors[]='crypto';continue;}
            update_option(self::OPT_AI.$provider,$enc,false);
        }
        $url=isset($_POST['mgoms_ai_local_url'])?esc_url_raw(trim(wp_unslash($_POST['mgoms_ai_local_url'])),['http','https']):''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw
        update_option(self::OPT_AI.'local_url',$url,false);
        update_option(self::OPT_AI.'local_model',isset($_POST['mgoms_ai_local_model'])?sanitize_text_field(wp_unslash($_POST['mgoms_ai_local_model'])):'',false);
        wp_safe_redirect(self::url().'&tab=settings&ai='.($errors?rawurlencode(implode(',',array_unique($errors))):'1').'#mgoms-ai');
        exit;
    }
    /** Karta „Klucz AI dla modułów MG” w Ustawieniach, tylko dla administratora. */
    private static function ai_panel(){
        if(!current_user_can('manage_options'))return;
        echo '<section class="mgoms-tile mgoms-panel mgoms-ai" id="mgoms-ai"><h3>'.esc_html(self::t('AI key for MG modules')).'</h3>';
        $state=isset($_GET['ai'])?sanitize_text_field(wp_unslash($_GET['ai'])):''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko komunikat po przekierowaniu z zapisu
        if($state==='1')echo '<div class="notice notice-success inline"><p>'.esc_html(self::t('AI settings saved.')).'</p></div>';
        elseif($state!=='')echo '<div class="notice notice-error inline"><p>'.esc_html(strpos($state,'crypto')!==false?self::t('This server cannot encrypt the key (OpenSSL with AES-256-GCM is missing). The key was not saved.'):self::t('Some keys have a wrong format and were not saved. An OpenAI key starts with sk-, a Claude key with sk-ant-, a Gemini key with AIza.')).'</p></div>';
        echo '<p class="mgoms-muted">'.esc_html(self::t('Enter the key once and every MG module with AI uses it. A module can still have its own key, which then takes priority. The key is stored encrypted, is never shown in full and is not included in settings backups.')).'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="mgoms_center_ai">';
        wp_nonce_field('mgoms_center_ai');
        foreach(self::AI_PROVIDERS as $provider=>$label){
            $stored=(string)get_option(self::OPT_AI.$provider,'');
            $hint=self::ai_hint($provider);
            echo '<p class="mgoms-option"><label for="mgoms-ai-'.esc_attr($provider).'"><strong>'.esc_html(self::t($label)).'</strong></label><br>';
            echo '<input type="password" class="regular-text" id="mgoms-ai-'.esc_attr($provider).'" name="mgoms_ai['.esc_attr($provider).']" value="" autocomplete="new-password" placeholder="'.esc_attr($hint!==''?sprintf(self::t('Saved key %s - leave empty to keep it'),$hint):self::t('No key')).'">';
            if($stored!==''&&$hint==='')echo '<span class="mgoms-muted">'.esc_html(self::t('The saved key cannot be read (WordPress security keys changed). Enter it again.')).'</span>';
            if($stored!=='')echo ' <label><input type="checkbox" name="mgoms_ai_delete['.esc_attr($provider).']" value="1"> '.esc_html(self::t('Delete key')).'</label>';
            echo '</p>';
        }
        $local=self::ai_local();
        echo '<p class="mgoms-option"><label>'.esc_html(self::t('Own server address')).'<br><input type="url" class="regular-text" name="mgoms_ai_local_url" value="'.esc_attr($local['url']).'" placeholder="https://"></label></p>';
        echo '<p class="mgoms-option"><label>'.esc_html(self::t('Own server model')).'<br><input type="text" class="regular-text" name="mgoms_ai_local_model" value="'.esc_attr($local['model']).'"></label></p>';
        echo '<p><button class="button button-primary">'.esc_html(self::t('Save AI settings')).'</button></p></form></section>';
    }
    /** Karta „Kolejność modułów w menu” (Twoje konto): pola z pozycją, strzałki ↑↓ przestawiają wiersze i numerują je od nowa. */
    /** Kolejność modułów dla zalogowanego użytkownika: 'menu' (menu boczne) albo 'dash' (karty na pulpicie, niezależne od menu). */
    private static function order_panel($which='menu'){
        $dash=$which==='dash';
        $mods=self::modules(true,$dash?'dash':'menu');
        $key=$dash?'dash':'menu';
        echo '<section class="mgoms-tile mgoms-panel mgoms-order" id="mgoms-order-'.esc_attr($key).'"><h3>'.esc_html(self::t($dash?'Order of cards on the dashboard':'Order of modules in the menu')).'</h3>';
        if(isset($_GET['order'])&&sanitize_key(wp_unslash($_GET['order']))===$key)echo '<div class="notice notice-success inline"><p>'.esc_html(self::t('Order saved.')).'</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tylko komunikat po przekierowaniu z zapisu
        if(count($mods)<2){echo '<p class="mgoms-muted">'.esc_html(self::t('You need at least two MG modules to change their order.')).'</p></section>';return;}
        echo '<p class="mgoms-muted">'.esc_html(self::t($dash?'Only for your account. Independent of the order in the side menu: until you change it, the cards follow the menu order.':'Only for your account: other users keep their own order. The Dashboard always stays at the top.')).'</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="mgoms_center_order"><input type="hidden" name="mgoms_order_for" value="'.esc_attr($key).'">';
        wp_nonce_field('mgoms_center_order');
        echo '<ol class="mgoms-order-list">';
        $i=0;
        foreach($mods as $id=>$m){
            $i++;
            $name=(string)$m['name'];
            echo '<li class="mgoms-order-item" style="--mg-c:'.esc_attr(self::color((string)$id)).'"><label><span class="screen-reader-text">'.esc_html(sprintf(self::t('Position of %s'),$name)).'</span><input type="number" class="small-text" min="1" max="99" name="mgoms_order['.esc_attr($id).']" value="'.esc_attr((string)$i).'"></label> <strong>'.esc_html($name).'</strong>';
            echo ' <span class="mgoms-order-move"><button type="button" class="button button-small" data-move="-1" aria-label="'.esc_attr(sprintf(self::t('Move %s up'),$name)).'">&uarr;</button> <button type="button" class="button button-small" data-move="1" aria-label="'.esc_attr(sprintf(self::t('Move %s down'),$name)).'">&darr;</button></span></li>';
        }
        echo '</ol><p><button class="button button-primary">'.esc_html(self::t('Save order')).'</button> <button class="button" name="mgoms_order_reset" value="1">'.esc_html(self::t($dash?'Same as the menu':'Restore default order')).'</button></p></form></section>';
    }
    /** Moduły, które zgłosiły kopię ustawień: [id => ['name'=>..., 'export'=>callable]]. */
    private static function backup_modules(){
        $out=[];
        foreach(self::modules() as $id=>$m)if(isset($m['backup']['export'])&&is_callable($m['backup']['export']))$out[$id]=['name'=>(string)$m['name'],'export'=>$m['backup']['export']];
        return $out;
    }
    /** Karta „Kopia ustawień wszystkich modułów” w zakładce Ustawienia (decyzja użytkownika 11.11.2026). */
    private static function backup_panel(){
        $mods=self::backup_modules();
        $form='<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="mgoms-inline-form"><input type="hidden" name="action" value="mgoms_center_backup">'.wp_nonce_field('mgoms_center_backup','_wpnonce',true,false);
        echo '<section class="mgoms-tile mgoms-panel mgoms-backup"><h3>'.esc_html(self::t('Settings backup of all modules')).'</h3>';
        if(!$mods){echo '<p class="mgoms-muted">'.esc_html(self::t('None of the installed MG modules offers a settings backup yet.')).'</p></section>';return;}
        echo '<p>'.esc_html(self::t('One click downloads the settings of every MG module below. Each file is restored in its own module (Backup and transfer tab), always with a preview and undo. API keys, passwords and wholesaler file links are not included.')).'</p>';
        echo '<ul class="mgoms-backup-list">';
        foreach($mods as $id=>$m){
            echo '<li>'.esc_html($m['name']);
            if(!class_exists('ZipArchive'))echo ' '.$form.'<input type="hidden" name="mgoms_module" value="'.esc_attr($id).'"><button class="button-link">'.esc_html(self::t('Download')).'</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $form: esc_url i wp_nonce_field
            echo '</li>';
        }
        echo '</ul>';
        if(class_exists('ZipArchive'))echo '<p>'.$form.'<button class="button button-primary">'.esc_html(self::t('Download settings backup of all modules')).'</button></form></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $form: esc_url i wp_nonce_field
        else echo '<p class="mgoms-muted">'.esc_html(self::t('This server cannot create ZIP files, so download each module separately.')).'</p>';
        echo '</section>';
    }
    /** Dane kopii jednego modułu jako JSON i nazwa pliku; błąd modułu nie psuje kopii pozostałych. */
    private static function backup_file($id,$m){
        try{$data=call_user_func($m['export']);}catch(Throwable $e){return null;}
        if(!is_array($data)||($data['format']??'')!=='mg-kopia')return null;
        $slug=sanitize_file_name((string)($data['modul']??('mg-'.$id)));
        $json=wp_json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        return is_string($json)?[$slug.'-kopia-'.wp_date('Y-m-d').'.json',$json]:null;
    }
    /** Pobranie kopii: ZIP wszystkich modułów albo plik JSON jednego modułu (gdy serwer nie ma ZipArchive). */
    public static function download_backup(){
        if(!current_user_can(self::capability()))wp_die(esc_html(self::t('Error')),403);
        check_admin_referer('mgoms_center_backup');
        $mods=self::backup_modules();
        $one=isset($_POST['mgoms_module'])?sanitize_key(wp_unslash($_POST['mgoms_module'])):'';
        if($one!==''){
            $file=isset($mods[$one])?self::backup_file($one,$mods[$one]):null;
            if(!$file)wp_die(esc_html(self::t('Error')),500);
            nocache_headers();
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="'.$file[0].'"');
            echo $file[1]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plik JSON do pobrania, nie HTML
            exit;
        }
        if(!class_exists('ZipArchive')||!$mods)wp_die(esc_html(self::t('Error')),500);
        require_once ABSPATH.'wp-admin/includes/file.php';
        $tmp=wp_tempnam('mgoms-kopia');
        $zip=new ZipArchive();
        if($zip->open($tmp,ZipArchive::OVERWRITE)!==true)wp_die(esc_html(self::t('Error')),500);
        $count=0;
        foreach($mods as $id=>$m){$file=self::backup_file($id,$m);if($file){$zip->addFromString($file[0],$file[1]);$count++;}}
        $zip->close();
        if(!$count){wp_delete_file($tmp);wp_die(esc_html(self::t('Error')),500);}
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="mgoms-kopia-ustawien-'.wp_date('Y-m-d').'.zip"');
        header('Content-Length: '.(int)filesize($tmp));
        readfile($tmp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- przesłanie pliku ZIP do pobrania
        wp_delete_file($tmp);
        exit;
    }
    /** Zakładka FAQ z wyszukiwarką (wzór rodziny MG); pytania w faq.php. */
    private static function faq_tab(){
        $file=self::$dir.'/faq.php';
        $faq=is_file($file)?include $file:[];
        $pl=strncmp((string)(function_exists('determine_locale')?determine_locale():get_locale()),'pl',2)===0;
        $ext=' target="_blank" rel="noopener"';
        echo '<main class="mgoms-main mgoms-faq"><section class="mgoms-tile mgoms-faq-intro"><h2>'.esc_html(self::t('Basic principles of MG OMS')).'</h2><div class="mgoms-faq-points">';
        foreach((array)($faq['zalozenia']??[]) as $z){
            if(!is_array($z)||count($z)<5)continue;
            echo '<div class="mgoms-faq-point"><span class="mgoms-about-icon" aria-hidden="true">'.esc_html((string)$z[0]).'</span><div><strong>'.esc_html((string)($pl?$z[3]:$z[1])).'</strong><p>'.esc_html((string)($pl?$z[4]:$z[2])).'</p></div></div>';
        }
        echo '</div>';
        if(get_option(self::OPT_HIDE_OTHERS,'no')!=='yes'){
            echo '<h3>'.esc_html(self::t('MG modules')).'</h3><ul class="mgoms-faq-modules">';
            foreach(self::CATALOG as $c)echo '<li><a href="'.esc_url(self::SHOP.'/'.$c['page'].'/').'"'.$ext.'>'.esc_html(self::t($c['name'])).'</a> · '.esc_html(self::t($c['text'])).'</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
            echo '</ul><p><a class="button button-primary" href="'.esc_url(self::SHOP).'"'.$ext.'>'.esc_html(self::t('See all modules on mgoms.pl')).'</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
        }
        echo '</section>';
        echo '<h2>'.esc_html(self::t('Questions and answers')).'</h2><p><label class="screen-reader-text" for="mgoms-faq-search">'.esc_html(self::t('Search the FAQ')).'</label><input type="search" id="mgoms-faq-search" class="regular-text" placeholder="'.esc_attr(self::t('Search the FAQ')).'"></p>';
        foreach((array)($faq['pytania']??[]) as $item){
            if(!is_array($item)||count($item)<4)continue;
            echo '<details class="mgoms-tile mgoms-release mgoms-faq-item"><summary><strong>'.esc_html((string)($pl?$item[2]:$item[0])).'</strong></summary><p>'.esc_html((string)($pl?$item[3]:$item[1])).'</p></details>';
        }
        echo '<p class="mgoms-muted mgoms-faq-empty" hidden>'.esc_html(self::t('No matching questions.')).'</p></main>';
    }
    /** Zakładka Dziennik zmian: wersje łącznika i pulpitu, zainstalowana otwarta (wzór rodziny MG). */
    private static function changelog_tab(){
        $file=self::$dir.'/changelog.php';
        $log=is_file($file)?include $file:[];
        $pl=strncmp((string)(function_exists('determine_locale')?determine_locale():get_locale()),'pl',2)===0;
        echo '<main class="mgoms-main"><p class="mgoms-muted">'.esc_html(sprintf(self::t('So far %d releases'),is_array($log)?count($log):0)).'</p>';
        foreach(is_array($log)?$log:[] as $version=>$entry){
            [$date,$items]=$entry;
            $current=(string)$version===self::VERSION;
            echo '<details class="mgoms-tile mgoms-release"'.($current?' open':'').'><summary><strong>'.esc_html((string)$version).'</strong> <span class="mgoms-muted">'.esc_html((string)$date).' · '.esc_html(sprintf(self::t('%d changes'),count($items))).'</span>'.($current?' <span class="mgoms-badge is-installed">'.esc_html(self::t('Installed')).'</span>':'').'</summary><ul>';
            foreach($items as $item)echo '<li>'.esc_html((string)($pl?$item[1]:$item[0])).'</li>';
            echo '</ul></details>';
        }
        echo '</main>';
    }
    /** Wtyczka, z której działa ta kopia łącznika: [nazwa, wersja] z nagłówka wtyczki (folder w wp-content/plugins). */
    private static function running_copy(){
        $base=defined('WP_PLUGIN_DIR')?wp_normalize_path(trailingslashit(WP_PLUGIN_DIR)):'';
        $dir=wp_normalize_path((string)self::$dir);
        $folder=($base!==''&&strpos($dir,$base)===0)?strtok(substr($dir,strlen($base)),'/'):'';
        if(!is_string($folder)||$folder==='')return ['',''];
        $file=self::installed()[$folder]??'';
        $data=($file!==''&&function_exists('get_plugins'))?((array)get_plugins())[$file]??[]:[];
        // Nazwa w nagłówku wtyczki ma opis po myślniku („MG Importownik – import XML…”): zostaje sama nazwa.
        $name=trim((string)preg_split('/\s+[–—-]\s+/u',(string)($data['Name']??$folder),2)[0]);
        return [$name!==''?$name:$folder,(string)($data['Version']??'')];
    }
    /**
     * Zakładka O MG OMS (wzór zaakceptowany przez użytkownika 15.11.2026, `wspolne/wzor-paska/o-mgoms.html`): wstęp z przejściami
     * do Dziennika zmian i FAQ, zasady rodziny MG dla klienta (fundament, te same słowa co mgoms.pl/nasze-zasady/), rodzina modułów
     * (wizytówka dla klienta z darmowego MG Zamówienia, tylko w tej zakładce, bez wyskakujących okien; ustawienie „Ukryj moduły MG,
     * których nie masz” zostawia tylko własne), dane tej instalacji do zgłoszenia (nic nie jest wysyłane) i pomoc.
     */
    private static function about_tab(){
        $logo=plugins_url('logo.webp',self::$dir.'/center.php');
        $ext=' target="_blank" rel="noopener"';
        $newtab='<span class="screen-reader-text">'.esc_html(self::t(' (opens in a new tab)')).'</span>';
        $sr=['span'=>['class'=>true]];
        $tab=static fn($t)=>self::url().'&tab='.$t;
        echo '<main class="mgoms-main mgoms-about">';
        // 1. Wstęp: czym jest MG OMS, cztery obietnice i szybkie przejścia.
        echo '<section class="mgoms-tile mgoms-about-hero"><img src="'.esc_url($logo).'" alt="" width="84" height="84"><div>';
        echo '<p class="mgoms-kicker">MG OMS · '.esc_html(self::t('WooCommerce plugins')).'</p><h2>MG OMS Center</h2>';
        echo '<p class="mgoms-about-lead">'.esc_html(self::t('MG OMS Center is the shared dashboard of the MG modules for WordPress and WooCommerce: one menu, the status of each module at a glance and quick access to its work.')).' '.esc_html(self::t('MG modules are Polish plugins for running a store: from orders and wholesalers to prices, stock, Allegro and reports.')).'</p>';
        echo '<ul class="mgoms-about-pills">';
        foreach(['One-time fee','No subscription','No telemetry','Works without our server'] as $p)echo '<li>'.esc_html(self::t($p)).'</li>';
        echo '</ul><div class="mgoms-about-actions">';
        echo '<a class="mgoms-about-btn is-main" href="'.esc_url($tab('changelog')).'">'.esc_html(self::t('What is new')).' <small>'.esc_html(self::t('Changelog')).' · '.esc_html(self::VERSION).'</small></a>';
        echo '<a class="mgoms-about-btn" href="'.esc_url($tab('faq')).'">'.esc_html(self::t('Questions and answers')).' <small>FAQ</small></a>';
        echo '<a class="mgoms-about-btn" href="'.esc_url($tab('settings')).'">'.esc_html(self::t('Dashboard settings')).'</a>';
        echo '<a class="mgoms-about-btn" href="'.esc_url(self::SHOP).'"'.$ext.'>mgoms.pl ↗'.wp_kses($newtab,$sr).'</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
        echo '</div><p class="mgoms-muted mgoms-about-meta">'.esc_html(self::t('Author')).': <a href="'.esc_url(self::SHOP).'"'.$ext.'>MG OMS</a>'.wp_kses($newtab,$sr).' · '.esc_html(self::t('Version')).' '.esc_html(self::VERSION).' · '.esc_html(self::t('Licence: GPL v2 or later.')).' '.esc_html(self::t('Polish team, support in Polish.')).'</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
        echo '</div></section>';
        // 2. Nasze zasady (fundament rodziny MG, wersja dla klienta).
        echo '<section aria-labelledby="mgoms-rules"><div class="mgoms-section-head"><h2 id="mgoms-rules">'.esc_html(self::t('Our principles')).'</h2><p class="mgoms-muted">'.esc_html(self::t('Promises we do not change. Every MG module, now and in the future, keeps them the same way.')).'</p></div><div class="mgoms-about-rules">';
        $rules=[
            ['💳','The software is yours',['You pay once, with no subscription and no fees per order.','Unlimited updates: all future versions of the module included.','No licence key, no activation and no telemetry.']],
            ['🛡️','Your store does not depend on us',['The version you bought always works, also without mgoms.pl.','You connect Allegro, AI and other services on your own accounts and keys, with no middleman.','From mgoms.pl only the list of new versions (with your consent) and the Contact form.']],
            ['🧩','Each module works on its own, more together',['Install only what you need.','A missing module causes no error, it only takes away an extra feature.','Together: one menu, one dashboard, the same store data.']],
            ['🔒','Your data under your control',['Data stays in WordPress and WooCommerce, with no parallel copy.','Bulk changes: preview, approval and undo.','Removing a module keeps its data unless you choose otherwise. GDPR in the WordPress privacy tools.']],
            ['⚡','Your store comes first',['A module error will not stop the page, the cart or the checkout.','Heavy work runs in the background, in batches.','No pop-up ads in the WordPress admin.']],
            ['🎁','The free MG Orders too',['The free module from the WordPress.org directory keeps the same principles, except those about payment.']],
        ];
        foreach($rules as $i=>[$icon,$title,$items]){
            echo '<article class="mgoms-tile mgoms-about-rule"><span class="mgoms-about-icon" aria-hidden="true">'.esc_html($icon).'</span><h3>'.esc_html(self::t($title)).'</h3><ul>';
            foreach($items as $item)echo '<li>'.esc_html(self::t($item)).'</li>';
            echo '</ul>';
            if($i===count($rules)-1)echo '<a class="mgoms-about-more" href="'.esc_url(self::SHOP.'/nasze-zasady/').'"'.$ext.'>'.esc_html(self::t('Full text of our principles on mgoms.pl')).' ↗'.wp_kses($newtab,$sr).'</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
            echo '</article>';
        }
        echo '</div></section>';
        // 3. Rodzina modułów MG: własne z wersją i „Otwórz”, pozostałe z opisem i linkiem do mgoms.pl (chyba że ukryte w Ustawieniach).
        $mine=self::modules(false);
        $installed=self::installed();
        $hide=get_option(self::OPT_HIDE_OTHERS,'no')==='yes';
        $family=[];
        foreach(self::CATALOG as $id=>$c)if(isset($mine[$id])||!$hide)$family[$id]=$c;
        foreach($mine as $id=>$m)if(!isset($family[$id]))$family[$id]=['page'=>'','name'=>(string)$m['name'],'folder'=>'','state'=>'available','text'=>''];
        echo '<section aria-labelledby="mgoms-family"><div class="mgoms-section-head"><h2 id="mgoms-family">'.esc_html(self::t($hide?'Your MG modules':'The MG module family')).'</h2>'.($hide?'':'<p class="mgoms-muted">'.esc_html(self::t('Each one works on its own. Add only what your store needs.')).'</p>').'</div><div class="mgoms-about-family">';
        foreach($family as $id=>$c){
            $have=isset($mine[$id]);
            $file=$installed[$c['folder']]??'';
            $name=self::menu_label(self::t($have?(string)$mine[$id]['name']:$c['name']));
            echo '<article class="mgoms-tile mgoms-about-mod" style="--mg-c:'.esc_attr(self::color((string)$id)).'"><div class="mgoms-about-mod-top"><b>'.esc_html($name).'</b>';
            if($have)echo '<span class="mgoms-about-tag is-have">'.esc_html(self::t('You have it')).(!empty($mine[$id]['version'])?' · '.esc_html((string)$mine[$id]['version']):'').'</span>';
            elseif($file!=='')echo '<span class="mgoms-about-tag">'.esc_html(self::t('Disabled')).'</span>';
            elseif($c['state']==='soon')echo '<span class="mgoms-about-tag">'.esc_html(self::t('Coming soon')).'</span>';
            else echo '<span class="mgoms-about-tag">'.esc_html(self::t('Add-on')).'</span>';
            echo '</div><div class="mgoms-about-mod-body">';
            $text=$c['text']!==''?self::t($c['text']):(isset(self::TAGLINES[$id])?self::t(self::TAGLINES[$id]):'');
            if($text!=='')echo '<p>'.esc_html($text).'</p>';
            if($have)echo '<a href="'.esc_url(self::url((string)$mine[$id]['page'])).'">'.esc_html(self::t('Open')).' →</a>';
            elseif($file!==''&&current_user_can('activate_plugins'))echo '<a href="'.esc_url(wp_nonce_url(admin_url('plugins.php?action=activate&plugin='.rawurlencode($file)),'activate-plugin_'.$file)).'">'.esc_html(sprintf(self::t('Enable %s'),$name)).'</a>';
            elseif($file===''&&!empty($c['page']))echo '<a href="'.esc_url(self::SHOP.'/'.$c['page'].'/').'"'.$ext.'>'.esc_html(self::t('See on mgoms.pl')).' ↗'.wp_kses($newtab,$sr).'</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
            echo '</div></article>';
        }
        echo '</div></section>';
        // 4. Ta instalacja: dane do zgłoszenia w pomocy; nic nie jest wysyłane, klient kopiuje je sam.
        [$copy_name,$copy_version]=self::running_copy();
        $consent=get_option(self::OPT_UPDATES,'');
        $check=$consent==='yes'?self::t('On'):($consent==='no'?self::t('Off'):self::t('Not chosen yet'));
        $wc=defined('WC_VERSION')?(string)WC_VERSION:'-';
        $facts=[
            [self::t('Dashboard version'),self::VERSION],
            [self::t('Running copy from'),trim($copy_name.' '.$copy_version)!==''?trim($copy_name.' '.$copy_version):'-'],
            [self::t('MG modules in this store'),sprintf(self::t('%1$d of %2$d'),count($mine),count(self::CATALOG))],
            [self::t('Checking for new versions'),$check],
            ['WordPress / WooCommerce / PHP',get_bloginfo('version').' / '.$wc.' / '.PHP_VERSION],
            [self::t('Admin language'),function_exists('determine_locale')?determine_locale():get_locale()],
            [self::t('Store data sent to mgoms.pl'),self::t('None')],
        ];
        $plain='';
        foreach($facts as [$k,$v])$plain.=$k.': '.$v."\n";
        foreach($mine as $m)$plain.=(string)$m['name'].' '.(string)($m['version']??'')."\n";
        echo '<section aria-labelledby="mgoms-install"><div class="mgoms-section-head"><h2 id="mgoms-install">'.esc_html(self::t('This installation')).'</h2><p class="mgoms-muted">'.esc_html(self::t('Useful when you write to support. Nothing is sent: you copy it yourself.')).'</p></div>';
        echo '<div class="mgoms-tile mgoms-about-install"><dl class="mgoms-about-facts">';
        foreach($facts as $i=>[$k,$v]){
            echo '<div><dt>'.esc_html($k).'</dt><dd>'.esc_html($v);
            if($i===3)echo ' · <a href="'.esc_url($tab('settings')).'">'.esc_html(self::t('change')).'</a>';
            echo '</dd></div>';
        }
        echo '</dl><details class="mgoms-about-copy"><summary>'.esc_html(self::t('Copy these details')).'</summary><label class="screen-reader-text" for="mgoms-about-plain">'.esc_html(self::t('Details of this installation')).'</label><textarea id="mgoms-about-plain" rows="'.esc_attr((string)min(16,substr_count($plain,"\n")+1)).'" readonly>'.esc_textarea(trim($plain)).'</textarea><button type="button" class="button" data-mgoms-copy="mgoms-about-plain" data-done="'.esc_attr(self::t('Copied')).'">'.esc_html(self::t('Copy')).'</button></details></div></section>';
        // 5. Pomoc i kontakt.
        echo '<section aria-labelledby="mgoms-help"><div class="mgoms-section-head"><h2 id="mgoms-help">'.esc_html(self::t('Help and contact')).'</h2></div><div class="mgoms-about-help">';
        $mail=self::t('contact@mgoms.pl');
        echo '<article class="mgoms-tile"><h3>💬 '.esc_html(self::t('Write to us')).'</h3><ul class="mgoms-about-links"><li><a href="'.esc_url('mailto:'.$mail).'">'.esc_html($mail).'</a></li><li>'.esc_html(self::t('or the Contact tab in each module')).'</li><li>'.esc_html(self::t('We answer in Polish.')).'</li></ul></article>';
        echo '<article class="mgoms-tile"><h3>📚 '.esc_html(self::t('Guides and FAQ')).'</h3><ul class="mgoms-about-links"><li><a href="'.esc_url($tab('faq')).'">'.esc_html(self::t('Questions and answers')).'</a> (FAQ)</li><li><a href="'.esc_url(self::SHOP.'/poradniki/').'"'.$ext.'>'.esc_html(self::t('Guides on mgoms.pl')).' ↗'.wp_kses($newtab,$sr).'</a></li><li><a href="'.esc_url($tab('changelog')).'">'.esc_html(self::t('Changelog')).'</a></li></ul></article>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
        echo '<article class="mgoms-tile"><h3>👤 '.esc_html(self::t('Your account')).'</h3><ul class="mgoms-about-links"><li><a href="'.esc_url(self::ACCOUNT_URL).'"'.$ext.'>'.esc_html(self::t('My account on mgoms.pl')).' ↗'.wp_kses($newtab,$sr).'</a></li><li>'.esc_html(self::t('downloads of your modules')).'</li></ul></article>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $ext to stałe atrybuty
        echo '</div></section></main>';
    }
}
