<?php
/**
 * Łącznik MG OMS Center. Ten sam katalog „oms-center” jest w każdym module MG.
 * Każda kopia zgłasza swoją wersję, a WordPress ładuje tylko najnowszą, więc menu MG OMS Center jest jedno.
 * Nie zmieniaj tego pliku w jednym module: zmiana idzie do wszystkich naraz, z wyższą wersją w center.php.
 * Od 1.1.0 prefiks `mgoms_` (wymóg WordPress.org: co najmniej 4 znaki). Stare kopie (do 1.0.27) obsługuje compat.php.
 */
if(!defined('ABSPATH'))exit;
$GLOBALS['mgoms_center_copies'][__DIR__]=(string)(preg_match('/const VERSION=\'([0-9.]+)\';/',(string)file_get_contents(__DIR__.'/center.php',false,null,0,4096),$mgoms_center_version)?$mgoms_center_version[1]:'0');
unset($mgoms_center_version);
if(!function_exists('mgoms_center_load')){
    /** Wszystkie wtyczki są już wczytane: wybierz najnowszą kopię łącznika. */
    function mgoms_center_load(){
        if(class_exists('MGOMS_Center',false))return;
        $copies=array_filter((array)($GLOBALS['mgoms_center_copies']??[]),static fn($dir)=>is_file($dir.'/center.php'),ARRAY_FILTER_USE_KEY);
        if(!$copies)return;
        uasort($copies,'version_compare');
        $dir=array_key_last($copies);
        try{
            require_once $dir.'/center.php';
            // Zgodność ze starymi modułami (plik opcjonalny, paczka dla WordPress.org go pomija).
            if(is_file($dir.'/compat.php'))require_once $dir.'/compat.php';
            MGOMS_Center::boot($dir);
        }catch(Throwable $e){
            // Bez łącznika każdy moduł wraca do własnego miejsca w menu i działa dalej.
            if(defined('WP_DEBUG')&&WP_DEBUG&&function_exists('error_log'))error_log('MG OMS Center: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG
        }
    }
    // Przed starym łącznikiem (-1000): gdy jest nowa kopia, stara już się nie wczytuje (compat.php).
    add_action('plugins_loaded','mgoms_center_load',-1001);
}
