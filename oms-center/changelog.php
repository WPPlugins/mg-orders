<?php
if(!defined('ABSPATH'))exit;
/**
 * Dziennik zmian MG OMS Center (łącznik i pulpit). Najnowsza wersja na górze.
 * Każda zmiana: [tekst angielski, tłumaczenie polskie].
 */
return [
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
