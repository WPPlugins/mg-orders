<?php
/**
 * Aplikacje MG OMS (2.0, projekt `pomysly/lacznik-2.0.md`, właściciel 06.12.2026): API `mgoms-mobile/v1`, klucze telefonów i komputerów, QR,
 * konta pracowników, sesje, dziennik pracy. Ten folder jest TYLKO w MG Zamówieniach (WordPress.org), więc każda poprawka bezpieczeństwa
 * dociera do sklepów zwykłą aktualizacją WordPressa. Wzorzec: `wspolne/oms-aplikacje/` w mg-oms-center, kopiowany przez `lacznik.sh` tylko do mg-orders.
 * Opcje, mety, rola, tabele, trasy i klucze mają te same nazwy co w łączniku 1.x (aplikacje działają bez ponownego parowania).
 * Wymaga pulpitu MG OMS Center (MGOMS_Center) w wersji z umową BRIDGE >= 1; bez niego nic nie robi.
 */
if(!defined('ABSPATH'))exit;

final class MGOMS_Orders_Api {
    /** Numer umowy z pulpitem (MGOMS_Center::BRIDGE), którego ta część potrzebuje. */
    const NEEDS_BRIDGE=1;
    private static $dir='';
    public static function boot($dir){
        self::$dir=$dir;
        add_action('admin_post_mgoms_orders_api_autoupdate',[__CLASS__,'save_autoupdate']);
        // 1.2.0: telefony z aplikacją MG OMS Mobile. Część dla aplikacji (mobile.php) jest wczytywana tylko wtedy, gdy sklep ma telefon,
        // który może jeszcze działać, oraz na stronie pulpitu: sklep bez telefonów nie płaci za nią ani zapytaniem, ani pamięcią (także
        // w WP-CLI, gdzie start WordPressa ma limit pamięci z php.ini; kod, który jej potrzebuje, woła MGOMS_Center::mobile()).
        if(self::mobile_on())self::mobile();
        else{
            add_action('load-toplevel_page_'.MGOMS_Center::SLUG,[__CLASS__,'mobile'],5);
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
    public static function desktop_cleanup(){ if(self::desktop_ready())MGOMS_Orders_Api_Desktop::cleanup(); }
    public static function privacy_exporters($list){
        $list=is_array($list)?$list:[];
        $list['mgoms-center-desktop']=['exporter_friendly_name'=>'MG OMS Desktop','callback'=>static fn($email,$page=1)=>self::mobile()&&self::desktop()?MGOMS_Orders_Api_Desktop::privacy_export($email,$page):['data'=>[],'done'=>true]];
        return $list;
    }
    public static function privacy_erasers($list){
        $list=is_array($list)?$list:[];
        $list['mgoms-center-desktop']=['eraser_friendly_name'=>'MG OMS Desktop','callback'=>static fn($email,$page=1)=>self::mobile()&&self::desktop()?MGOMS_Orders_Api_Desktop::privacy_erase($email,$page):['items_removed'=>false,'items_retained'=>false,'messages'=>[],'done'=>true]];
        return $list;
    }
    public static function privacy_policy(){
        if(!function_exists('wp_add_privacy_policy_content')||get_option('mgoms_center_desktop_db','')==='')return;
        if(self::mobile()&&self::desktop())wp_add_privacy_policy_content('MG OMS Center',MGOMS_Orders_Api_Desktop::privacy_policy_text());
    }
    private static function worker($user){ return $user instanceof WP_User&&in_array(MGOMS_Center::WORKER_ROLE,(array)$user->roles,true); }
    public static function block_worker($user){
        return self::worker($user)?new WP_Error('mgoms_worker',esc_html(MGOMS_Center::t('This account works only in the MG OMS Desktop app.'))):$user;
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
        return is_array($all)&&(int)($all[MGOMS_Center::OPT_MOBILE_ON]??0)>time();
    }
    /** Czy w ostatnich 30 dniach odebrano dostęp telefonowi (znacznik w opcjach wczytywanych na start, bez zapytania). */
    public static function mobile_revoked(){
        $all=function_exists('wp_load_alloptions')?wp_load_alloptions():[];
        return is_array($all)&&(int)($all[MGOMS_Center::OPT_MOBILE_REVOKED]??0)>time();
    }
    /** Sama bramka punktu aplikacji (bez tras), tylko dla żądań do niego: każdy klucz dostaje 401 „klucz”. */
    public static function mobile_gate(){
        if(self::mobile_request()&&self::mobile())MGOMS_Orders_Api_Mobile::routes();
    }
    /** 1.4.0: część dla aplikacji MG OMS Desktop (desktop.php: konta, logowanie, pakowanie); wczytywana razem z mobile.php, plik opcjonalny. */
    public static function desktop(){
        if(class_exists('MGOMS_Orders_Api_Desktop',false))return true;
        if(self::$dir===''||!is_file(self::$dir.'/desktop.php')||!class_exists('MGOMS_Orders_Api_Mobile',false))return false;
        try{
            require_once self::$dir.'/desktop.php';
            MGOMS_Orders_Api_Desktop::boot(self::$dir);
            // Zgodność: moduły (np. MG Allegro) pytają o kontekst zadania przez dawną nazwę klasy.
            if(!class_exists('MGOMS_Center_Desktop',false))class_alias('MGOMS_Orders_Api_Desktop','MGOMS_Center_Desktop');
            return true;
        }catch(Throwable $e){
            if(defined('WP_DEBUG')&&WP_DEBUG&&function_exists('error_log'))error_log('MG OMS Desktop: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG
            return false;
        }
    }
    public static function mobile(){
        if(class_exists('MGOMS_Orders_Api_Mobile',false))return true;
        if(self::$dir===''||!is_file(self::$dir.'/mobile.php'))return false;
        try{
            require_once self::$dir.'/mobile.php';
            MGOMS_Orders_Api_Mobile::boot(self::$dir);
            if(!class_exists('MGOMS_Center_Mobile',false))class_alias('MGOMS_Orders_Api_Mobile','MGOMS_Center_Mobile');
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
    /** Plik główny MG Zamówień (do ustawienia automatycznych aktualizacji) albo '' poza MG Zamówieniami (np. w teście). */
    private static function plugin_file(){
        $f=dirname(self::$dir).'/mg-orders.php';
        return is_file($f)?plugin_basename($f):'';
    }
    /**
     * Karta „automatyczne aktualizacje” w zakładce aplikacji (projekt łącznika 2.0, punkt 6; fundament 5: bez nachalności):
     * tylko administrator z prawem aktualizacji wtyczek, tylko gdy WordPress pozwala i aktualizacje MG Zamówień nie są automatyczne;
     * „Nie, dziękuję” chowa ją na stałe dla tej osoby. Nic nie włącza się samo (zasada 12).
     */
    public static function autoupdate_card(){
        $file=self::plugin_file();
        if($file===''||!current_user_can('update_plugins')||!function_exists('wp_is_auto_update_enabled_for_type')||!wp_is_auto_update_enabled_for_type('plugin'))return;
        if(in_array($file,(array)get_site_option('auto_update_plugins',[]),true)||get_user_meta(get_current_user_id(),'mgoms_orders_api_autoupdate',true)==='nie')return;
        $f=static fn($v,$label,$cls)=>'<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="mgoms-inline-form"><input type="hidden" name="action" value="mgoms_orders_api_autoupdate"><input type="hidden" name="mgoms_wybor" value="'.esc_attr($v).'">'.wp_nonce_field('mgoms_orders_api_autoupdate','_wpnonce',true,false).'<button class="button'.esc_attr($cls).'">'.esc_html($label).'</button></form>';
        echo '<div class="mgoms-box mgoms-autoupdate"><div class="mgoms-box-body"><p><strong>'.esc_html(MGOMS_Orders_Api_Mobile::x('Security fixes for the apps come with MG Orders updates.')).'</strong> '.esc_html(MGOMS_Orders_Api_Mobile::x('Turn on automatic updates for this plugin so they arrive without you having to remember.')).'</p><p>'.$f('tak',MGOMS_Orders_Api_Mobile::x('Turn on automatic updates'),' button-primary').' '.$f('nie',MGOMS_Orders_Api_Mobile::x('No, thanks'),'').'</p></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $f: esc_url, esc_attr, esc_html, wp_nonce_field
    }
    public static function save_autoupdate(){
        if(!current_user_can('update_plugins'))wp_die(esc_html(MGOMS_Center::t('Error')),403);
        check_admin_referer('mgoms_orders_api_autoupdate');
        $v=isset($_POST['mgoms_wybor'])?sanitize_key(wp_unslash($_POST['mgoms_wybor'])):'';
        $file=self::plugin_file();
        if($v==='tak'&&$file!==''){
            $list=(array)get_site_option('auto_update_plugins',[]);
            if(!in_array($file,$list,true)){$list[]=$file;update_site_option('auto_update_plugins',array_values($list));}
        }elseif($v==='nie')update_user_meta(get_current_user_id(),'mgoms_orders_api_autoupdate','nie');
        wp_safe_redirect(MGOMS_Center::url().'&tab=apps');
        exit;
    }
}
