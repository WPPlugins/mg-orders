<?php
if(!defined('ABSPATH'))exit;
/**
 * Dziennik zmian MG OMS Center (łącznik i pulpit). Najnowsza wersja na górze.
 * Każda zmiana: [tekst angielski, tłumaczenie polskie].
 */
return [
    '1.7.0'=>['2026-12-05',[
        ['MG OMS Center dashboard (connector 1.7.0): new look of Settings and Employees and apps: a section menu on the left, clear cards with switches, employee list with filters and a save bar.','Pulpit MG OMS Center (łącznik 1.7.0): nowy wygląd Ustawień oraz Pracowników i aplikacji: menu sekcji z lewej, czytelne karty z przełącznikami, lista pracowników z filtrami i belka zapisu.'],
        ['MG OMS Center dashboard (connector 1.7.0): light or dark look of the dashboard, chosen by each person (light by default).','Pulpit MG OMS Center (łącznik 1.7.0): jasny albo ciemny wygląd pulpitu, wybierany przez każdą osobę (domyślnie jasny).'],
    ]],
    '1.6.11'=>['2026-12-04',[
        ['MG OMS Center dashboard (connector 1.6.11): better protection of employee cards in the MG OMS Desktop app. Recommended update.','Pulpit MG OMS Center (łącznik 1.6.11): lepsza ochrona kart pracowników w aplikacji MG OMS Desktop. Zalecana aktualizacja.'],
    ]],
    '1.6.10'=>['2026-12-04',[
        ['MG OMS Center dashboard (connector 1.6.10): security fixes and stronger privacy limits in the MG OMS apps. Recommended update.','Pulpit MG OMS Center (łącznik 1.6.10): poprawki bezpieczeństwa i mocniejsze granice prywatności w aplikacjach MG OMS. Zalecana aktualizacja.'],
    ]],
    '1.6.9'=>['2026-11-30',[
        ['MG OMS Center dashboard (connector 1.6.9): the MG OMS Desktop app shows an employee card (packing today, this week and month, best day, all packages, average time, mistakes, the last 7 days and what the person is packing now) and can print a ready shipping label from a shipping module on a computer with "Shipping data"; the connector buys nothing.','Pulpit MG OMS Center (łącznik 1.6.9): aplikacja MG OMS Desktop pokazuje kartę pracownika (pakowanie dziś, w tym tygodniu i miesiącu, najlepszy dzień, wszystkie paczki, średni czas, pomyłki, ostatnie 7 dni i co osoba teraz pakuje) i może wydrukować gotową etykietę przesyłki z modułu przesyłek na komputerze z „Danymi do wysyłki”; łącznik niczego nie kupuje.'],
        ['MG OMS Center dashboard (connector 1.6.9): module tasks of the MG OMS Desktop app know the profile and the rights of the employee, so a module can leave out amounts itself for an employee without the right to amounts.','Pulpit MG OMS Center (łącznik 1.6.9): zadania modułów w aplikacji MG OMS Desktop znają profil i prawa pracownika, więc moduł może sam pominąć kwoty pracownikowi bez prawa do kwot.'],
    ]],
    '1.6.8'=>['2026-11-29',[
        ['MG OMS Center dashboard (connector 1.6.8): in the MG OMS apps the order list shows up to 3 items with pictures, whether the order is paid, cash on delivery, has a tracking number or a buyer note, since when it has its status and the dispatch deadline; the order details show the pickup point and the invoice data (only on a computer with "Shipping data").','Pulpit MG OMS Center (łącznik 1.6.8): w aplikacjach MG OMS lista zamówień pokazuje do 3 pozycji ze zdjęciami, czy zamówienie jest opłacone, za pobraniem, ma numer przesyłki albo uwagę kupującego, od kiedy ma swój stan i termin wysyłki; szczegóły zamówienia pokazują punkt odbioru i dane do faktury (tylko na komputerze z „Danymi do wysyłki”).'],
        ['MG OMS Center dashboard (connector 1.6.8): sales channels can have a full badge (for example a black Empik badge with white text) and tags from the channel module next to the badge (for example "Smart" at Allegro); in packing the MG OMS Desktop app shows the channel, the dispatch deadline, the payment method and larger product pictures.','Pulpit MG OMS Center (łącznik 1.6.8): kanały sprzedaży mogą mieć pełną plakietkę (np. czarną Empik z białym napisem) i znaczniki od modułu kanału obok plakietki (np. „Smart” przy Allegro); w pakowaniu aplikacja MG OMS Desktop pokazuje kanał, termin wysyłki, metodę płatności i większe zdjęcia produktów.'],
    ]],
    '1.6.7'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.7): new permission of a computer "Shipping data" (delivery address, phone, buyer note and order notes) for packing: selected by itself when you allow packing on a new computer, off for existing computers until you select it, never for phones; in the profiles Warehouse worker, Manager and Administrator it is on by default. Who turned it on or off is in the log, and the privacy policy text describes it.','Pulpit MG OMS Center (łącznik 1.6.7): nowe uprawnienie komputera „Dane do wysyłki” (adres dostawy, telefon, uwaga kupującego i notatki zamówienia) do pakowania: zaznacza się samo, gdy pozwolisz na pakowanie na nowym komputerze, dla istniejących komputerów wyłączone, dopóki go nie zaznaczysz, nigdy dla telefonów; w profilach Magazynier, Kierownik i Administrator domyślnie włączone. Kto je włączył albo wyłączył, widać w dzienniku, a opisuje je tekst do polityki prywatności.'],
    ]],
    '1.6.6'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.6): the MG OMS Desktop app takes from MG Zamówienia the default status after packing set in the store, the same rule of overdue orders, the number of shipped orders with own statuses (for example "Shipped") and the average shipping time, the whole number of orders in the packing queue and in the pick list (also over 100) and the dispatch deadline from the sales channel.','Pulpit MG OMS Center (łącznik 1.6.6): aplikacja MG OMS Desktop bierze z MG Zamówień domyślny stan po spakowaniu ustawiony w sklepie, tę samą regułę zaległych zamówień, liczbę wysłanych z własnymi stanami (np. „Wysłane”) i średni czas wysyłki, pełną liczbę zamówień w kolejce pakowania i w kompletacji (także ponad 100) oraz termin „wyślij do” z kanału sprzedaży.'],
    ]],
    '1.6.5'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.5): in the MG OMS apps the order details show whether it is paid, the tracking numbers (MG Zamówienia, Allegro) and the Allegro frame (Smart, cash on delivery, ship by, pickup point), and amounts of an order are in its own currency (for example EUR from Allegro).','Pulpit MG OMS Center (łącznik 1.6.5): w aplikacjach MG OMS szczegóły zamówienia pokazują, czy jest opłacone, numery przesyłek (MG Zamówienia, Allegro) i ramkę Allegro (Smart, pobranie, wyślij do, punkt odbioru), a kwoty zamówienia są w jego walucie (np. EUR z Allegro).'],
        ['MG OMS Center dashboard (connector 1.6.5): search finds orders also by tracking number and, with the consent for buyer data, by company, delivery address, e-mail and phone; products also by EAN from the fields _ean and _gtin; the pick list splits MG Magazyn kits into their parts; "Low stock" uses the threshold of each product.','Pulpit MG OMS Center (łącznik 1.6.5): szukanie znajduje zamówienia także po numerze przesyłki, a przy zgodzie na dane kupujących po firmie, adresie dostawy, e-mailu i telefonie; produkty także po EAN z pól _ean i _gtin; kompletacja rozbija zestawy MG Magazyn na składniki; „Niski stan” bierze próg każdego produktu.'],
    ]],
    '1.6.4'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.4): "Employees and apps" is only a tab of the dashboard (next to Dashboard and Settings), without its own item in the side menu.','Pulpit MG OMS Center (łącznik 1.6.4): „Pracownicy i aplikacje” to tylko zakładka pulpitu (obok Pulpitu i Ustawień), bez osobnej pozycji w menu bocznym.'],
        ['MG OMS Center dashboard (connector 1.6.4): the MG OMS apps get all order statuses of WooCommerce with the number of orders, in the groups of the MG Zamówienia board (New, In progress, Completed and so on), and can list all orders, not only those of the last days.','Pulpit MG OMS Center (łącznik 1.6.4): aplikacje MG OMS dostają wszystkie stany zamówień WooCommerce z liczbą zamówień, w grupach z tablicy MG Zamówień (Nowe, W realizacji, Zakończone itd.), i mogą pokazać wszystkie zamówienia, nie tylko z ostatnich dni.'],
    ]],
    '1.6.3'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.3): fixed: after packing an order, "My work" and the team results of today in the MG OMS Desktop app showed the old numbers for up to 10 minutes; they are now counted again at once (also after packing outside the app).','Pulpit MG OMS Center (łącznik 1.6.3): poprawka: po spakowaniu zamówienia „Moja praca” i dzisiejsze wyniki zespołu w aplikacji MG OMS Desktop pokazywały stare liczby do 10 minut; teraz liczą się od razu (także po pakowaniu poza aplikacją).'],
    ]],
    '1.6.2'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.2): the MG OMS Desktop app shows how many packages an account has packed since the beginning (from MG Zamówienia), in "My work" and, for the Manager and the Administrator, for each person of the team in the packing day.','Pulpit MG OMS Center (łącznik 1.6.2): aplikacja MG OMS Desktop pokazuje, ile paczek konto spakowało od początku (z MG Zamówień), w „Moja praca” i, dla Kierownika i Administratora, przy każdej osobie zespołu w dniu pakowania.'],
    ]],
    '1.6.1'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.1): every employee can choose an own theme of the MG OMS apps, saved with the account (system by default in the ready profiles); sending the settings of a profile to the accounts keeps the theme chosen by each employee.','Pulpit MG OMS Center (łącznik 1.6.1): każdy pracownik może wybrać własny motyw aplikacji MG OMS, zapisany przy jego koncie (w gotowych profilach domyślnie systemowy); rozesłanie ustawień profilu do kont zostawia motyw wybrany przez pracownika.'],
        ['MG OMS Center dashboard (connector 1.6.1): the MG OMS apps can save how they address the employee (he, she or neutral, neutral by default); only the employee sets it in the app, and it is included in the export of personal data of the account.','Pulpit MG OMS Center (łącznik 1.6.1): aplikacje MG OMS mogą zapisać, jak zwracać się do pracownika (on, ona albo neutralnie, domyślnie neutralnie); ustawia to tylko sam pracownik w aplikacji, a pole jest w eksporcie danych osobowych konta.'],
    ]],
    '1.6.0'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.6.0): phones, computers and employee accounts have their own menu item "Employees and apps" right after the Dashboard (also a tab of the dashboard); Settings link to it, and old addresses open the new tab.','Pulpit MG OMS Center (łącznik 1.6.0): telefony, komputery i konta pracowników mają własną pozycję menu „Pracownicy i aplikacje” zaraz po Pulpicie (także zakładka pulpitu); Ustawienia prowadzą do niej, a stare adresy otwierają nową zakładkę.'],
        ['MG OMS Center dashboard (connector 1.6.0): employees are shown as cards (initials in the colour of the profile, state, card and PIN, computers, last login) with a search and a "Manage" menu; a new employee is added with a wizard in 5 numbered steps (who it is, profile, login, computers, done), which can print the employee card at once and shows the password with a "Copy" button.','Pulpit MG OMS Center (łącznik 1.6.0): pracownicy jako karty (inicjały w kolorze profilu, stan, karta i PIN, komputery, ostatnie logowanie) z wyszukiwarką i menu „Zarządzaj”; nowego pracownika dodaje kreator w 5 ponumerowanych krokach (kto to, profil, logowanie, komputery, gotowe), który od razu drukuje kartę pracownika i pokazuje hasło z przyciskiem „Kopiuj”.'],
        ['MG OMS Center dashboard (connector 1.6.0): the card has the tabs Employees, Profiles and rights, Computers, Phones, Log and settings, and a tutorial in bubbles (7 steps, like in MG Importownik) that starts once by itself and can be started again; the tutorial changes nothing in the store.','Pulpit MG OMS Center (łącznik 1.6.0): karta ma zakładki Pracownicy, Profile i prawa, Komputery, Telefony, Dziennik i ustawienia oraz samouczek w dymkach (7 kroków, jak w MG Importownik), który startuje sam raz i da się go uruchomić ponownie; samouczek niczego w sklepie nie zmienia.'],
    ]],
    '1.5.2'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.5.2): the activity of employees is kept per computer, so renaming a computer no longer splits the statistics (older entries are moved); a new button "Delete the collected activity data" with a preview (how many entries, which accounts) and confirmation.','Pulpit MG OMS Center (łącznik 1.5.2): aktywność pracowników jest zapisywana według komputera, więc zmiana nazwy komputera nie dzieli już statystyk (starsze wpisy przeniesione); nowy przycisk „Usuń zebrane dane aktywności” z podglądem (ile wpisów, których kont) i potwierdzeniem.'],
    ]],
    '1.5.1'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.5.1): own profiles for employee accounts: copy any profile, give it your own name and change its rights and default settings (for example "E-commerce + warehouse"); rename and delete (an own profile with accounts is deleted after moving them to another profile, with a preview); at most 20. The app gets the profile, its name and the ready profile it is based on.','Pulpit MG OMS Center (łącznik 1.5.1): własne profile kont pracowników: skopiuj dowolny profil, nadaj własną nazwę i zmień jego prawa i ustawienia domyślne (np. „E-commerce + magazyn”); zmiana nazwy i usuwanie (własny profil z kontami usuwa się po przeniesieniu ich na inny profil, z podglądem); najwyżej 20. Aplikacja dostaje profil, jego nazwę i gotowy profil, na którym się opiera.'],
        ['MG OMS Center dashboard (connector 1.5.1): a work log of the apps (logins and changes: tasks with result and undo, packing, take-overs) with filters for the MG OMS Desktop app; the new read right "Work log of the team" (Administrator and Manager by default; without it only own entries); the storage period in Settings (180 days by default), older entries are deleted in the background; export and erasure in the WordPress privacy tools and a text for the privacy policy.','Pulpit MG OMS Center (łącznik 1.5.1): dziennik pracy aplikacji (logowania i zmiany: zadania z wynikiem i cofnięciem, pakowanie, przejęcia) z filtrami dla aplikacji MG OMS Desktop; nowe prawo odczytu „Dziennik pracy zespołu” (domyślnie Administrator i Kierownik; bez niego tylko własne wpisy); okres przechowywania w Ustawieniach (domyślnie 180 dni), starsze wpisy kasowane w tle; eksport i usuwanie w narzędziach prywatności WordPressa i tekst do polityki prywatności.'],
        ['MG OMS Center dashboard (connector 1.5.1): logins and logouts of employees with the way of login and the reason of logout; optional recording of the activity of employees (off by default; only the administrator sees the time in the app per day and computer; the employees must be informed in advance); pinned tiles of the dashboard saved with the account.','Pulpit MG OMS Center (łącznik 1.5.1): logowania i wylogowania pracowników ze sposobem logowania i powodem wylogowania; opcjonalny zapis aktywności pracowników (domyślnie wyłączony; czas w aplikacji według dnia i komputera widzi tylko administrator; pracowników trzeba wcześniej uprzedzić); przypięte kafle pulpitu zapisane przy koncie.'],
    ]],
    '1.5.0'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.5.0): the MG OMS Desktop app can change store data through the tasks of MG modules (orders, products, prices, offers, content), only on a computer with the new permission "Changes of store data" (off by default), only under the write rights of the profile, always after a preview, with a log entry and, where the module allows, with undo; the cost of AI is shown in the preview.','Pulpit MG OMS Center (łącznik 1.5.0): aplikacja MG OMS Desktop może zmieniać dane sklepu przez zadania modułów MG (zamówienia, produkty, ceny, oferty, treści), tylko na komputerze z nowym uprawnieniem „Zmiany danych sklepu” (domyślnie wyłączone), tylko w ramach praw zapisu profilu, zawsze po podglądzie, z wpisem w dzienniku i, gdzie moduł na to pozwala, z cofnięciem; koszt AI widać w podglądzie.'],
        ['MG OMS Center dashboard (connector 1.5.0): the "MG OMS apps" card has tabs (Phones, Computers, Accounts and profiles, Log and settings); every permission is either read (blue) or write (red), in rights of profiles, settings of computers and badges on the device lists. The right "Team" is split into "Team results" (read) and "Taking over packing" (write).','Pulpit MG OMS Center (łącznik 1.5.0): karta „Aplikacje MG OMS” ma zakładki (Telefony, Komputery, Konta i profile, Dziennik i ustawienia); każde uprawnienie jest do odczytu (niebieskie) albo do zapisu (czerwone), w prawach profili, ustawieniach komputerów i znaczkach na listach urządzeń. Prawo „Zespół” rozdzielone na „Wyniki zespołu” (odczyt) i „Przejmowanie pakowania” (zapis).'],
    ]],
    '1.4.1'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.4.1): a fourth ready profile for employee accounts, E-commerce (offers, Allegro, import, prices): dashboard with module cards, statistics, amounts, products, orders (view) and store status, without packing, the pick list and the team; buyer data off by default. Its start screen is the E-commerce panel, where modules can show their own sections.','Pulpit MG OMS Center (łącznik 1.4.1): czwarty gotowy profil kont pracowników, E-commerce (oferty, Allegro, import, ceny): pulpit z kartami modułów, statystyki, kwoty, produkty, zamówienia (podgląd) i stan sklepu, bez pakowania, kompletacji i zespołu; dane kupujących domyślnie wyłączone. Ekran startowy to Panel e-commerce, w którym moduły mogą pokazać swoje sekcje.'],
    ]],
    '1.4.0'=>['2026-11-28',[
        ['MG OMS Center dashboard (connector 1.4.0): new "Employee accounts" card in Settings (administrators only) for the MG OMS Desktop app: add an employee or use an existing WordPress account, a separate app password (shown once), profile Administrator, Manager or Warehouse worker, hiding on the login list, allowed computers, disabling; login by a list of accounts or by typing the name, or with a printed employee card and a PIN; logout after inactivity, one login per account (on by default); a computer can be pinned to the workstation mode; a log of accounts and logins. A new account gets the role "MG Employee" and cannot log in to the WordPress dashboard.','Pulpit MG OMS Center (łącznik 1.4.0): nowa karta „Konta pracowników” w Ustawieniach (tylko administrator) dla aplikacji MG OMS Desktop: dodanie pracownika albo istniejącego konta WordPressa, osobne hasło do aplikacji (pokazane raz), profil Administrator, Kierownik albo Magazynier, ukrycie na liście logowania, dozwolone komputery, wyłączenie; logowanie listą kont albo wpisaną nazwą albo wydrukowaną kartą pracownika z PIN-em; wylogowanie po bezczynności, jedno logowanie na konto (domyślnie włączone); komputer można przypiąć do trybu stanowiska; dziennik kont i logowań. Nowe konto dostaje rolę „MG Pracownik” i nie loguje się do kokpitu WordPressa.'],
        ['MG OMS Center dashboard (connector 1.4.0): profiles have rights you can change (orders, amounts, buyer data, statistics, products, pick list, store status, module cards, packing, team) and default settings (screen after login, text size, contrast, animations, screen reader voice, sounds) that a new account gets; after a preview you can send them to all accounts of the profile and undo the last sending.','Pulpit MG OMS Center (łącznik 1.4.0): profile mają prawa do zmiany (zamówienia, kwoty, dane kupujących, statystyki, produkty, kompletacja, stan sklepu, karty modułów, pakowanie, zespół) i ustawienia domyślne (ekran po zalogowaniu, wielkość tekstu, kontrast, animacje, lektor, dźwięki), które dostaje nowe konto; po podglądzie można je rozesłać do wszystkich kont profilu i cofnąć ostatnie rozesłanie.'],
        ['MG OMS Center dashboard (connector 1.4.0): a computer can get the permission "Packing" (off by default): a logged-in employee with this right packs orders of MG Orders from the app (start, stop, finish), the first change of store data from the app. The app also gets the numbers for the Manager panel and My work (orders to pack, shipped, shortages, team packing), without amounts.','Pulpit MG OMS Center (łącznik 1.4.0): komputer może dostać uprawnienie „Pakowanie” (domyślnie wyłączone): zalogowany pracownik z tym prawem pakuje zamówienia MG Zamówień z aplikacji (zacznij, przerwij, zakończ), to pierwsza zmiana danych sklepu z aplikacji. Aplikacja dostaje też liczby do Panelu kierownika i Mojej pracy (do spakowania, wysłane, braki, pakowanie zespołu), bez kwot.'],
        ['MG OMS Center dashboard (connector 1.4.0): cards and list entries with a coloured stripe on the side have square corners.','Pulpit MG OMS Center (łącznik 1.4.0): karty i wpisy list z kolorowym paskiem z boku mają proste rogi.'],
    ]],
    '1.3.5'=>['2026-11-27',[
        ['MG OMS Center dashboard (connector 1.3.5): new setting "Show the version number next to modules in the menu" (off by default, changed only by an administrator): the side menu shows the installed version next to each MG module.','Pulpit MG OMS Center (łącznik 1.3.5): nowe ustawienie „Pokaż numer wersji przy modułach w menu” (domyślnie wyłączone, zmienia je tylko administrator): w menu bocznym przy każdym module MG widać wersję zainstalowanej wtyczki.'],
        ['MG OMS Center dashboard (connector 1.3.5): the MG OMS apps are in Settings, in the "MG OMS apps" card: 📱 Phone (as before) and 💻 Computer for the coming MG OMS Desktop app (the same key, profiles and view-only scope; the device limit, the log and revoking access are shared). The old "Phone app" tab leads to this card.','Pulpit MG OMS Center (łącznik 1.3.5): aplikacje MG OMS są w Ustawieniach, w karcie „Aplikacje MG OMS”: 📱 Telefon (jak dotąd) i 💻 Komputer dla przyszłej aplikacji MG OMS Desktop (ten sam klucz, profile i podgląd bez zmian; limit urządzeń, dziennik i odbieranie dostępu są wspólne). Dawna zakładka „Aplikacja na telefon” prowadzi do tej karty.'],
        ['MG OMS Center dashboard (connector 1.3.5): the dashboard header shows orders to ship (opens the order list), sales today compared with yesterday (the amount only for people with access to reports) and modules that need attention (scrolls to the card); below the tagline, links to the phone and computer apps.','Pulpit MG OMS Center (łącznik 1.3.5): belka pulpitu pokazuje zamówienia do wysłania (otwiera listę zamówień), sprzedaż dziś w porównaniu z wczoraj (kwota tylko dla osób z dostępem do raportów) i moduły do uwagi (przewija do karty); pod podpisem odnośniki do aplikacji na telefon i na komputer.'],
    ]],
    '1.3.4'=>['2026-11-27',[
        ['MG OMS Center dashboard (connector 1.3.4): sales channels can link to their offer list filtered to a product and to their listing form with the chosen products (only addresses in this store admin).','Pulpit MG OMS Center (łącznik 1.3.4): kanały sprzedaży mogą prowadzić do swojej listy ofert z filtrem na produkt i do formularza wystawiania z wybranymi produktami (tylko adresy w panelu tego sklepu).'],
    ]],
    '1.3.3'=>['2026-11-22',[
        ['MG OMS Center dashboard (connector 1.3.3): colour of MG Reklama on the dashboard.','Pulpit MG OMS Center (łącznik 1.3.3): kolor MG Reklama na pulpicie.'],
    ]],
    '1.3.2'=>['2026-11-22',[
        ['Phones for the MG OMS Mobile app have their own dashboard tab, Phone app (before: a section of Settings, which now links to it).','Telefony dla aplikacji MG OMS Mobile mają własną zakładkę pulpitu „Aplikacja na telefon” (wcześniej sekcja zakładki Ustawienia, która teraz do niej prowadzi).'],
        ['Colours of MG Porównywarki and MG Blog on the dashboard.','Kolory MG Porównywarki i MG Blog na pulpicie.'],
    ]],
    '1.3.1'=>['2026-11-21',[
        ['MG OMS Mobile app: order statuses have the colours and groups set in MG Orders, and the order list can be filtered by status group.','Aplikacja MG OMS Mobile: stany zamówień mają kolory i grupy ustawione w MG Zamówieniach, a listę zamówień można zawęzić do grupy stanów.'],
        ['MG OMS Mobile app: an order from a module the phone does not see still shows where it came from (channel name and colour), without the seller account.','Aplikacja MG OMS Mobile: zamówienie z modułu, którego telefon nie widzi, pokazuje, skąd jest (nazwa i kolor kanału), bez konta sprzedawcy.'],
    ]],
    '1.3.0'=>['2026-11-21',[
        ['Sales channels: MG modules that sell elsewhere (MG Allegro, later other marketplaces) can show their channel with its colour, the state of product offers and listing many products at once after a preview. Without such a module nothing changes.','Kanały sprzedaży: moduły MG, które sprzedają gdzie indziej (MG Allegro, później inne rynki), mogą pokazać swój kanał z kolorem, stan ofert produktów i wystawianie wielu produktów naraz po podglądzie. Bez takiego modułu nic się nie zmienia.'],
        ['MG OMS Mobile app: every order shows its sales channel (for example Allegro, in its colour) and the order list can be filtered by channel.','Aplikacja MG OMS Mobile: każde zamówienie pokazuje swój kanał sprzedaży (np. Allegro, w jego kolorze), a listę zamówień można zawęzić do kanału.'],
        ['Dashboard: with MG Allegro and without MG Magazyn, the MG Magazyn entry among other modules says what the two do together (information only).','Pulpit: przy MG Allegro bez MG Magazyn pozycja MG Magazyn wśród innych modułów mówi, co oba moduły dają razem (tylko informacja).'],
    ]],
    '1.2.2'=>['2026-11-21',[
        ['A shop manager revokes access only of the phones they added; a phone added by someone else is revoked by an administrator. New setting for administrators in the Phones section: "Shop managers can revoke access of staff phones" (off by default), also for phones of other people without administrator rights; a phone added by an administrator is always revoked only by an administrator. The server checks this too, and the phone log shows who revoked access and when the setting changed.','Kierownik sklepu odbiera dostęp tylko telefonom, które sam dodał; telefonowi dodanemu przez kogoś innego dostęp odbiera administrator. Nowe ustawienie dla administratora w sekcji Telefony: „Kierownicy sklepu mogą odbierać dostęp telefonom pracowników” (domyślnie wyłączone), także telefonom innych osób bez uprawnień administratora; telefonowi dodanemu przez administratora dostęp odbiera zawsze tylko administrator. Serwer też to sprawdza, a dziennik telefonów pokazuje, kto odebrał dostęp i kiedy zmieniono ustawienie.'],
    ]],
    '1.2.1'=>['2026-11-21',[
        ['A phone that is disabled only for now (the person who added it lost shop manager rights, the dashboard is for administrators only, the account cannot be read) is no longer removed from the app: the store answers "disabled" and the phone works again by itself when the rights come back.','Telefon wyłączony tylko na chwilę (osoba, która go dodała, straciła uprawnienia kierownika sklepu, pulpit jest tylko dla administratorów, konta nie da się odczytać) nie znika już z aplikacji: sklep odpowiada „wyłączony”, a telefon zaczyna działać sam, gdy uprawnienia wrócą.'],
        ['A phone can send at most 120 requests a minute, so a stolen key cannot overload the store until access is revoked.','Telefon może wysłać najwyżej 120 zapytań na minutę, więc wykradziony klucz nie obciąży sklepu do czasu odebrania dostępu.'],
        ['After you revoke access, the panel says that the app removes the store the next time it connects (within 30 days).','Po odebraniu dostępu panel mówi, że aplikacja usunie sklep, gdy następnym razem się połączy (w ciągu 30 dni).'],
        ['Phones section and Settings tab in German.','Sekcja Telefony i zakładka Ustawienia po niemiecku.'],
    ]],
    '1.2.0'=>['2026-11-20',[
        ['New Phones section in Settings for the free MG OMS Mobile app (Android, view only): add a phone with a QR code shown once, choose what it sees (amounts, statistics, orders, products, pick list, store status, buyer data and modules; ready templates Full view and Warehouse: no amounts), change it later and revoke access at once. Every change goes to the phone log.','Nowa sekcja Telefony w Ustawieniach dla darmowej aplikacji MG OMS Mobile (Android, tylko podgląd): dodajesz telefon kodem QR pokazanym raz, wybierasz, co widzi (kwoty, statystyki, zamówienia, produkty, kompletacja, stan sklepu, dane kupujących i moduły; gotowe wzory Pełny podgląd i Magazyn: bez kwot), zmieniasz to później i od razu odbierasz dostęp. Każda zmiana trafia do dziennika telefonów.'],
        ['The phone connects only to your store, never through mgoms.pl. The store opens a read-only access point for the app only when a phone is added. The phone key works only there, is stored as a hash and stops working when access is revoked, when the QR code is not scanned within 15 minutes, after 90 days without use or when the person who added the phone loses shop manager rights.','Telefon łączy się wyłącznie z Twoim sklepem, nigdy przez mgoms.pl. Sklep otwiera punkt dostępu tylko do odczytu dla aplikacji dopiero po dodaniu telefonu. Klucz telefonu działa tylko tam, w bazie jest jego skrót i przestaje działać po odebraniu dostępu, gdy kod QR nie zostanie zeskanowany w 15 minut, po 90 dniach bez użycia albo gdy osoba, która dodała telefon, straci uprawnienia kierownika sklepu.'],
        ['Notifications in the app: new order, new digital order, paid order ready to ship, refund or cancellation, WP-Cron not running and stuck task queue. Notification texts never contain buyer data or amounts.','Powiadomienia w aplikacji: nowe zamówienie, nowe zamówienie cyfrowe, zamówienie opłacone do wysłania, zwrot albo anulowanie, niedziałający WP-Cron i stojąca kolejka zadań. Tekst powiadomienia nigdy nie zawiera danych kupujących ani kwot.'],
        ['Answers for the app are never stored by cache plugins, servers or CDNs, and without a valid phone key the store answers only "no access".','Odpowiedzi dla aplikacji nie trafiają do pamięci podręcznej wtyczek, serwera ani CDN, a bez ważnego klucza telefonu sklep odpowiada tylko „brak dostępu”.'],
        ['MG modules can show more in the app (details of their card, notifications, store status, product sections). A phone without access to amounts sees only the values a module marked as safe.','Moduły MG mogą pokazać w aplikacji więcej (szczegóły karty, powiadomienia, stan sklepu, sekcje produktu). Telefon bez dostępu do kwot widzi tylko wartości, które moduł oznaczył jako bezpieczne.'],
    ]],
    '1.1.4'=>['2026-11-17',[
        ['FAQ: the question about updates describes unlimited updates (all future versions included).','FAQ: pytanie o aktualizacje opisuje bezterminowe aktualizacje (wszystkie przyszłe wersje w cenie).'],
    ]],
    '1.1.3'=>['2026-11-17',[
        ['Unlimited updates: all future versions of the module included. The dashboard shows the newest version of each module, also a new major version.','Bezterminowe aktualizacje: wszystkie przyszłe wersje modułu w cenie. Pulpit pokazuje najnowszą wersję każdego modułu, także nową wersję główną.'],
    ]],
    '1.1.2'=>['2026-11-17',[
        ['Old links to the MG OMS Center dashboard open the dashboard again instead of a "no access" message.','Stare odnośniki do pulpitu MG OMS Center znowu otwierają pulpit zamiast komunikatu o braku dostępu.'],
    ]],
    '1.1.1'=>['2026-11-17',[
        ['The remaining internal names (page address and styles) also use the mgoms prefix. Old links to the dashboard still work and saved AI keys move over automatically.','Pozostałe nazwy wewnętrzne (adres strony i style) też mają prefiks mgoms. Stare odnośniki do pulpitu działają, a zapisane klucze AI przechodzą same.'],
    ]],
    '1.1.0'=>['2026-11-17',[
        ['New internal names (prefix mgoms_) required by the WordPress.org plugin directory. Your settings, AI keys and menu order move over automatically; modules with the older connector keep working.','Nowe nazwy wewnętrzne (prefiks mgoms_) wymagane przez katalog wtyczek WordPress.org. Ustawienia, klucze AI i kolejność menu przechodzą same; moduły ze starszym łącznikiem działają dalej.'],
    ]],
    '1.0.27'=>['2026-11-15',[
        ['New About MG OMS tab: quick links to the changelog and FAQ, our principles, the MG module family and the details of this installation to copy for support (nothing is sent).','Nowa zakładka O MG OMS: szybkie przejście do Dziennika zmian i FAQ, nasze zasady, rodzina modułów MG i dane tej instalacji do skopiowania przy zgłoszeniu (nic nie jest wysyłane).'],
        ['Dashboard: long module names on cards no longer break in the middle of a word on narrower screens.','Pulpit: długie nazwy modułów na kartach nie łamią się już w środku słowa na węższych ekranach.'],
    ]],
    '1.0.26'=>['2026-11-15',[
        ['New dashboard: each module card in its own colour, three in a row, large module names, status in a frame and numbers in clear tiles; the header in the MG OMS colours.','Nowy pulpit: karta każdego modułu w jego kolorze, trzy w rzędzie, duże nazwy modułów, stan w ramce i liczby w czytelnych kafelkach; nagłówek w barwach MG OMS.'],
        ['Settings: the order of cards on the dashboard can now be set separately from the order in the side menu.','Ustawienia: kolejność kart na pulpicie ustawisz teraz osobno od kolejności w menu bocznym.'],
        ['Other MG modules shown as one calm row instead of large cards.','Pozostałe moduły MG pokazane jednym spokojnym wierszem zamiast dużych kart.'],
    ]],
    '1.0.25'=>['2026-11-13',[
        ['AI key for MG modules: Google Gemini added next to OpenAI, Claude and an own server.','Klucz AI dla modułów MG: doszedł Google Gemini obok OpenAI, Claude i własnego serwera.'],
    ]],
    '1.0.24'=>['2026-11-13',[
        ['Tasks for MG Agent: a module can mark tasks that return personal data, so the Agent hides it before sending anything to the AI company.','Zadania dla MG Agenta: moduł może oznaczyć zadania zwracające dane osobowe, żeby Agent ukrył je przed wysłaniem do firmy AI.'],
    ]],
    '1.0.23'=>['2026-11-13',[
        ['Tasks for MG Agent: reserved parameter names checked when a module registers its tasks.','Zadania dla MG Agenta: zastrzeżone nazwy parametrów sprawdzane przy zgłoszeniu zadań przez moduł.'],
    ]],
    '1.0.22'=>['2026-11-13',[
        ['Tasks for MG Agent: progress of work running in the background, stricter checks of choice parameters.','Zadania dla MG Agenta: postęp pracy w tle, ściślejsze sprawdzanie parametrów z wyborem.'],
    ]],
    '1.0.21'=>['2026-11-13',[
        ['Groundwork for MG Agent: modules can register their tasks with checked parameters, permissions and common error codes. Nothing changes on screen yet.','Przygotowanie pod MG Agenta: moduły mogą zgłaszać swoje zadania ze sprawdzaniem parametrów, uprawnień i wspólnymi kodami błędów. Na ekranie na razie nic się nie zmienia.'],
    ]],
    '1.0.20'=>['2026-11-12',[
        ['Settings: one AI key for all MG modules (OpenAI, Claude or your own server), stored encrypted; a module can still use its own key.','Ustawienia: jeden klucz AI dla wszystkich modułów MG (OpenAI, Claude albo własny serwer), zapisany zaszyfrowany; moduł może dalej mieć własny klucz.'],
    ]],
    '1.0.19'=>['2026-11-12',[
        ['Settings: each user can set the order of MG modules in the side menu; the dashboard tiles follow the same order.','Ustawienia: każdy użytkownik ustawia sobie kolejność modułów MG w menu bocznym; kafelki na pulpicie układają się tak samo.'],
    ]],
    '1.0.18'=>['2026-11-12',[
        ['MG B2B card: now a paid add-on available on mgoms.pl.','Karta MG B2B: teraz dodatek płatny do kupienia na mgoms.pl.'],
    ]],
    '1.0.17'=>['2026-11-12',[
        ['The MG OMS Center menu is collapsed by default, like other WordPress menus; you can keep it expanded in Settings.','Menu MG OMS Center jest domyślnie zwinięte, jak inne menu WordPressa; rozwinięcie włączysz w Ustawieniach.'],
        ['Scripts loaded the WordPress way (no inline script tags).','Skrypty dołączane tak, jak zaleca WordPress (bez wstawek script w treści strony).'],
    ]],
    '1.0.16'=>['2026-11-12',[
        ['MG Raporty card: now a paid add-on available on mgoms.pl.','Karta MG Raporty: teraz dodatek płatny do kupienia na mgoms.pl.'],
    ]],
    '1.0.15'=>['2026-11-12',[
        ['Contact address in English: contact@mgoms.pl (in Polish: kontakt@mgoms.pl).','Adres kontaktowy po angielsku: contact@mgoms.pl (po polsku: kontakt@mgoms.pl).'],
    ]],
    '1.0.14'=>['2026-11-12',[
        ['Settings: open the MG OMS dashboard after logging in.','Ustawienia: po zalogowaniu otwieraj pulpit MG OMS.'],
        ['Settings: hide MG modules you do not have (dashboard cards and FAQ list).','Ustawienia: ukryj moduły MG, których nie masz (karty na pulpicie i lista w FAQ).'],
        ['Settings: who can see the dashboard: administrators and shop managers, or administrators only.','Ustawienia: kto widzi pulpit: administratorzy i kierownicy sklepu albo tylko administratorzy.'],
    ]],
    '1.0.13'=>['2026-11-12',[
        ['New MG OMS logo on the dashboard.','Nowe logo MG OMS na pulpicie.'],
        ['New MG Raporty card.','Nowa karta MG Raporty.'],
    ]],
    '1.0.12'=>['2026-11-12',[
        ['Author shown as the MG OMS brand (mgoms.pl).','Autor podany jako marka MG OMS (mgoms.pl).'],
        ['New FAQ tab with search: the most common questions about the dashboard, updates and backups.','Nowa zakładka FAQ z wyszukiwarką: najczęstsze pytania o pulpit, aktualizacje i kopie.'],
        ['The About tab is now called About MG OMS, with a clearer layout and clickable links.','Zakładka „O Pulpicie” to teraz „O MG OMS”, z czytelniejszym układem i klikalnymi linkami.'],
    ]],
    '1.0.11'=>['2026-11-11',[
        ['Settings tab: one button downloads the settings backup of all MG modules (ZIP with a file for each module).','Zakładka Ustawienia: jeden przycisk pobiera kopię ustawień wszystkich modułów MG (ZIP z plikiem każdego modułu).'],
        ['Each file is restored in its own module, with a preview and undo; without ZIP support on the server, each module is downloaded separately.','Każdy plik wczytujesz w jego module, z podglądem i cofnięciem; gdy serwer nie obsługuje ZIP, kopię każdego modułu pobierasz osobno.'],
    ]],
    '1.0.10'=>['2026-11-11',[
        ['New tabs on the dashboard: Settings, Changelog and About the dashboard.','Nowe zakładki na pulpicie: Ustawienia, Dziennik zmian i O Pulpicie.'],
        ['Settings: turn checking for new versions of MG modules on or off.','Ustawienia: włączanie i wyłączanie sprawdzania nowych wersji modułów MG.'],
        ['Settings: choose whether the MG OMS Center menu stays expanded on every admin page.','Ustawienia: wybór, czy menu MG OMS Center jest zawsze rozwinięte na każdej stronie panelu.'],
        ['Shorter names in the side menu, without „MG” (the MG icon is already there). Plugin names do not change.','Krótsze nazwy w menu bocznym, bez „MG” (ikona MG już tam jest). Nazwy wtyczek się nie zmieniają.'],
        ['MG OMS Center version in the dashboard header, with a link to the changelog.','Wersja MG OMS Center w nagłówku pulpitu, z linkiem do dziennika zmian.'],
    ]],
    '1.0.9'=>['2026-11-10',[
        ['Cards of modules you do not have lead to the module page on mgoms.pl.','Karty modułów, których nie masz, prowadzą do strony modułu na mgoms.pl.'],
        ['New MG B2B card.','Nowa karta MG B2B.'],
    ]],
    '1.0.8'=>['2026-11-10',[
        ['New version notice next to the module, only after your consent; nothing about your store is sent.','Powiadomienie o nowej wersji przy module, tylko po Twojej zgodzie; nic o sklepie nie jest wysyłane.'],
    ]],
    '1.0.7'=>['2026-11-10',[
        ['Security fixes from Plugin Check (WordPress.org).','Poprawki bezpieczeństwa z Plugin Check (WordPress.org).'],
    ]],
    '1.0.6'=>['2026-11-10',[
        ['MG Orders right below the Dashboard, new card description.','MG Zamówienia zaraz pod Pulpitem, nowy opis karty.'],
    ]],
    '1.0.5'=>['2026-11-10',[
        ['New MG Cennik card.','Nowa karta MG Cennik.'],
    ]],
    '1.0.4'=>['2026-11-10',[
        ['English texts with a Polish translation.','Teksty po angielsku z polskim tłumaczeniem.'],
    ]],
    '1.0.3'=>['2026-11-10',[
        ['Module catalog: MG Wyszukiwacz, MG Allegro and MG Orders.','Katalog modułów: MG Wyszukiwacz, MG Allegro i MG Zamówienia.'],
    ]],
    '1.0.2'=>['2026-11-09',[
        ['Links and dashboard footer lead to mgoms.pl.','Linki i stopka pulpitu prowadzą na mgoms.pl.'],
    ]],
    '1.0.1'=>['2026-11-09',[
        ['MG OMS Center menu always expanded.','Menu MG OMS Center zawsze rozwinięte.'],
    ]],
    '1.0.0'=>['2026-11-08',[
        ['One shared MG OMS Center menu and a dashboard with a tile for each MG module.','Wspólne menu MG OMS Center i pulpit z kafelkiem każdego modułu MG.'],
    ]],
];
