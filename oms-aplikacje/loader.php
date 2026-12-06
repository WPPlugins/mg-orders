<?php
/**
 * Aplikacje MG OMS w MG Zamówieniach (2.0). Wczytywane po pulpicie MG OMS Center (ten ładuje się na plugins_loaded -1001).
 * Jedna kopia w sklepie (tylko MG Zamówienia), więc bez wyboru wersji. Błąd tej części nie wyłącza pulpitu ani sklepu (fundament 15).
 */
if(!defined('ABSPATH'))exit;
if(!function_exists('mgoms_orders_api_load')){
    function mgoms_orders_api_load(){
        if(class_exists('MGOMS_Orders_Api',false)||!class_exists('MGOMS_Center',false))return;
        if(!defined('MGOMS_Center::BRIDGE')||MGOMS_Center::BRIDGE<1)return; // pulpit starszy niż 2.0: API daje jeszcze stara kopia łącznika
        try{
            require_once __DIR__.'/aplikacje.php';
            MGOMS_Orders_Api::boot(__DIR__);
        }catch(Throwable $e){
            if(defined('WP_DEBUG')&&WP_DEBUG&&function_exists('error_log'))error_log('MG OMS aplikacje: '.$e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tylko przy WP_DEBUG
        }
    }
    add_action('plugins_loaded','mgoms_orders_api_load',-900);
}
