<?php
if(!defined('ABSPATH'))exit;

/**
 * Standard „Kanały sprzedaży” (łącznik 1.3.0, decyzja właściciela 20.11.2026, zgłoszenie #42: „to ma działać jak na baselinker”).
 * Plik wczytuje dopiero pierwsze użycie (MGOMS_Center::channels() i pokrewne), więc sklep bez modułów sprzedażowych za niego nie płaci.
 *
 * Moduł sprzedażowy (MG Allegro; MG Zamówienia zgłasza też kanał wtyczki spoza rodziny, np. Empik, gdy ta wtyczka działa) zgłasza kanały opcjonalnym kluczem `kanaly`
 * we wpisie `mgoms_center_modules`. Bez niego (albo bez modułu) kanału po prostu nie ma; nic innego się nie zmienia (zasada 6).
 *   'kanaly' => [[
 *     'id'             => 'allegro',            // [a-z0-9_-]{1,40}, unikalny w rodzinie ('sklep' zajęte: zwykłe zamówienia sklepu)
 *     'nazwa'          => 'Allegro',            // tekst w języku panelu (moduł tłumaczy sam)
 *     'kolor'          => '#ff5a00',            // #rrggbb; ikonki i oznaczenia zamówień (także w MG OMS Mobile)
 *     'ikona'          => 'https://…/allegro.svg', // opcjonalnie: adres pliku modułu (https albo adres sklepu)
 *     'styl'           => 'obrys'|'pelny',      // 1.6.8: wygląd plakietki: obrys w kolorze kanału (domyślnie) albo pełne tło w kolorze kanału i biały napis
 *     'zamowienia'     => ['meta' => '_mga_order_id'],                    // zamówienia kanału mają tę metę (niepustą)…
 *                         // albo ['meta' => '_mgmp_kanal', 'wartosc' => 'empik'] (moduł z kilkoma kanałami)
 *     'zamowienie'     => callable(WC_Order $o): bool,    // opcjonalnie: dokładniejsze sprawdzenie jednego zamówienia
 *     'konto'          => callable(WC_Order $o): string,  // opcjonalnie: konto sprzedawcy w kanale (np. login Allegro przy kilku kontach);
 *                                                         // dana sprzedawcy, nie kupującego (bez zgody na dane kupujących)
 *     'oferty'         => callable(int[] $ids): [id => ['stan' => 'jest'|'zakonczona'|'blad'|'kolejka'|'brak', 'link' => adres?, 'tekst' => opis?,
 *                         'lista' => adres?]],   // 1.3.4: 'lista' = lista ofert modułu w panelu sklepu z filtrem na ten produkt
 *     'wystaw_podglad' => callable(int[] $ids): ['dodane' => int[], 'pominiete' => [id => powód]],  // tylko podgląd, nic nie zmienia
 *     'wystaw'         => callable(int[] $ids): ['dodane' => int[], 'pominiete' => [id => powód]],  // dodanie do kolejki kanału
 *                         // 1.3.4: podgląd i wystaw mogą zwrócić też 'adres' = formularz wystawiania modułu z zaznaczonymi produktami
 *   Adresy 'lista' i 'adres' przechodzą tylko, gdy prowadzą do panelu tego sklepu (ten sam host co admin_url, ścieżka panelu); inne = ''.
 *   ]]
 * Meta zamówień to jawna deklaracja właściciela danej (zasada 8): łącznik tylko ją czyta, żeby filtr i liczniki szły jednym zapytaniem.
 * Funkcje modułu są wywoływane z ochroną (błąd modułu = brak danych tego kanału, nigdy błąd strony), tylko gdy bieżący użytkownik
 * ma uprawnienie modułu (`capability`, domyślnie manage_woocommerce) i tylko dla najwyżej 500 produktów naraz.
 * 1.6.8 (decyzja MENADŻERA 29.11.2026, R3): znaczniki zamówienia od modułu kanału (np. „Smart” przy Allegro) z filtra
 *   `mgoms_order_channel_tags( array $tags, WC_Order $order, string $kanal )` → [['id' => 'smart', 'nazwa' => 'Smart'], …]; obsługuje go tylko moduł kanału.
 * „Wystaw” wymaga wcześniejszego podglądu tych samych produktów przez tę samą osobę w ciągu 15 minut (zasada 11: hurtem nigdy bez podglądu).
 */
class MGOMS_Center_Channels{
    const STATES=['jest','zakonczona','blad','kolejka','brak'];
    const MAX_IDS=500;
    const PREVIEW_TTL=900;
    /** Zgłoszone kanały w tym żądaniu (id => opis z funkcjami modułu). */
    private static $all=null;

    /** Kanały z wpisów modułów, sprawdzone: [id => ['id','nazwa','kolor','ikona','modul','zamowienia'=>[meta,wartosc]|null, funkcje…]]. Pierwszy moduł z danym id wygrywa. */
    public static function all(){
        if(self::$all!==null)return self::$all;
        $out=[];
        foreach(MGOMS_Center::modules(false) as $mid=>$m){
            if(!is_array($m['kanaly']??null))continue;
            foreach(array_slice($m['kanaly'],0,10) as $c){
                if(!is_array($c))continue;
                $id=is_string($c['id']??null)?$c['id']:'';
                if(!preg_match('/^[a-z0-9_-]{1,40}\z/',$id)||$id==='sklep'||isset($out[$id]))continue;
                $name=self::text($c['nazwa']??'',60);
                if($name==='')continue;
                $z=is_array($c['zamowienia']??null)?$c['zamowienia']:[];
                $meta=is_string($z['meta']??null)&&preg_match('/^[A-Za-z0-9_-]{1,64}\z/',$z['meta'])?$z['meta']:'';
                $out[$id]=[
                    'id'=>$id,'nazwa'=>$name,'kolor'=>self::color($c['kolor']??null),'ikona'=>self::icon($c['ikona']??null),'modul'=>(string)$mid,'styl'=>($c['styl']??'')==='pelny'?'pelny':'obrys',
                    'capability'=>is_string($m['capability']??null)&&$m['capability']!==''?$m['capability']:'manage_woocommerce',
                    'zamowienia'=>$meta!==''?[$meta,is_scalar($z['wartosc']??null)&&(string)$z['wartosc']!==''?(string)$z['wartosc']:null]:null,
                    'zamowienie'=>is_callable($c['zamowienie']??null)?$c['zamowienie']:null,
                    'konto'=>is_callable($c['konto']??null)?$c['konto']:null,
                    'oferty'=>is_callable($c['oferty']??null)?$c['oferty']:null,
                    'wystaw_podglad'=>is_callable($c['wystaw_podglad']??null)?$c['wystaw_podglad']:null,
                    'wystaw'=>is_callable($c['wystaw']??null)?$c['wystaw']:null,
                ];
            }
        }
        return self::$all=$out;
    }
    /** Opis kanału bez funkcji modułu (do pokazania). */
    public static function public_info($c){
        return ['id'=>$c['id'],'nazwa'=>$c['nazwa'],'kolor'=>$c['kolor'],'ikona'=>$c['ikona'],'modul'=>$c['modul'],'styl'=>$c['styl'],
            'zamowienia'=>$c['zamowienia']!==null,'oferty'=>$c['oferty']!==null,'wystaw'=>$c['wystaw']!==null&&$c['wystaw_podglad']!==null];
    }
    /** Kanał zamówienia (pierwszy pasujący) albo null = zwykłe zamówienie sklepu. */
    public static function order_channel($order){
        if(!is_object($order)||!method_exists($order,'get_meta'))return null;
        foreach(self::all() as $c){
            if($c['zamowienie']){
                $r=self::call($c['zamowienie'],$order);
                if($r===true)return $c;
                if($r===false)continue;
            }
            if($c['zamowienia']===null)continue;
            $v=(string)$order->get_meta($c['zamowienia'][0]);
            if($v!==''&&($c['zamowienia'][1]===null||$v===$c['zamowienia'][1]))return $c;
        }
        return null;
    }
    /** 1.6.8: znaczniki zamówienia od modułu kanału (filtr mgoms_order_channel_tags): [{id, nazwa}], najwyżej 5; błąd modułu = []. */
    public static function tags($c,$order){
        if(!is_array($c)||!is_object($order))return [];
        try{$raw=apply_filters('mgoms_order_channel_tags',[],$order,(string)$c['id']);}catch(Throwable $e){return [];}
        $out=[];
        foreach(array_slice(is_array($raw)?$raw:[],0,5) as $t){
            $id=is_array($t)&&is_string($t['id']??null)?$t['id']:'';
            $name=is_array($t)?self::text($t['nazwa']??'',30):'';
            if(preg_match('/^[a-z0-9_-]{1,20}\z/',$id)&&$name!==''&&!isset($out[$id]))$out[$id]=['id'=>$id,'nazwa'=>$name];
        }
        return array_values($out);
    }
    /** Konto sprzedawcy w kanale dla zamówienia (np. login Allegro) albo '' (moduł go nie podaje albo funkcja zawiodła). */
    public static function account($c,$order){
        return is_array($c)&&$c['konto']?self::text(self::call($c['konto'],$order),60):'';
    }
    /** Stan ofert kanału dla listy produktów: [id => ['stan','link','tekst']], każdy podany produkt ma wpis (domyślnie „brak”). */
    public static function offers($id,$ids){
        $c=self::channel($id);
        $ids=self::ids($ids);
        $out=[];
        foreach($ids as $pid)$out[$pid]=['stan'=>'brak','link'=>'','tekst'=>'','lista'=>''];
        if(!$c||!$c['oferty']||!$ids||!current_user_can($c['capability']))return $out;
        $raw=self::call($c['oferty'],$ids);
        foreach(is_array($raw)?$raw:[] as $pid=>$o){
            $pid=(int)$pid;
            if(!isset($out[$pid])||!is_array($o))continue;
            $st=is_string($o['stan']??null)&&in_array($o['stan'],self::STATES,true)?$o['stan']:'brak';
            $out[$pid]=['stan'=>$st,'link'=>self::url($o['link']??''),'tekst'=>self::text($o['tekst']??'',200),'lista'=>self::admin_link($o['lista']??'')];
        }
        return $out;
    }
    /**
     * Podgląd „wystaw na kanał”: co trafi do kolejki, a co zostanie pominięte i dlaczego. Nic nie zmienia.
     * Zwraca ['dodane'=>int[],'pominiete'=>[id=>powód],'token'=>…] albo null (brak kanału, funkcji albo uprawnienia).
     */
    public static function list_preview($id,$ids){
        $c=self::channel($id);
        $ids=self::ids($ids);
        if(!$c||!$c['wystaw_podglad']||!$c['wystaw']||!$ids||!current_user_can($c['capability']))return null;
        $r=self::result(self::call($c['wystaw_podglad'],$ids),$ids);
        if($r===null)return null;
        $r['token']=wp_generate_password(20,false);
        set_transient(self::preview_key($r['token']),['u'=>get_current_user_id(),'k'=>$c['id'],'h'=>self::hash($ids)],self::PREVIEW_TTL);
        return $r;
    }
    /** „Wystaw”: dodanie do kolejki kanału, tylko po podglądzie tych samych produktów (token z list_preview, jednorazowy). */
    public static function list_add($id,$ids,$token){
        $c=self::channel($id);
        $ids=self::ids($ids);
        if(!$c||!$c['wystaw']||!$ids||!current_user_can($c['capability'])||!is_string($token)||!preg_match('/^[A-Za-z0-9]{20}\z/',$token))return null;
        $p=get_transient(self::preview_key($token));
        delete_transient(self::preview_key($token));
        if(!is_array($p)||(int)($p['u']??0)!==get_current_user_id()||($p['k']??'')!==$c['id']||!hash_equals((string)($p['h']??''),self::hash($ids)))return null;
        return self::result(self::call($c['wystaw'],$ids),$ids);
    }

    /* ===================== Zamówienia: filtr i liczniki jednym zapytaniem ===================== */

    /**
     * Warunek SQL „zamówienie należy do kanału” (albo, dla 'sklep', do żadnego kanału z metą), dla tabeli zamówień HPOS ($col = o.id)
     * albo starego zapisu ($col = p.ID). Zwraca [sql, parametry] albo null (kanał bez mety zamówień).
     */
    public static function order_where($id,$hpos,$col){
        global $wpdb;
        $meta=$hpos?"{$wpdb->prefix}wc_orders_meta":$wpdb->postmeta;
        $fk=$hpos?'order_id':'post_id';
        $one=static function($c)use($meta,$fk,$col){
            $sql="EXISTS (SELECT 1 FROM {$meta} cm WHERE cm.{$fk}={$col} AND cm.meta_key=%s AND ".($c['zamowienia'][1]===null?"cm.meta_value<>''":'cm.meta_value=%s').')';
            return [$sql,$c['zamowienia'][1]===null?[$c['zamowienia'][0]]:[$c['zamowienia'][0],$c['zamowienia'][1]]];
        };
        if($id==='sklep'){
            $sql=[];$args=[];
            foreach(self::all() as $c){
                if($c['zamowienia']===null)continue;
                [$s,$a]=$one($c);
                $sql[]='NOT '.$s;
                $args=array_merge($args,$a);
            }
            return $sql?[implode(' AND ',$sql),$args]:['1=1',[]];
        }
        $c=self::channel($id);
        return $c&&$c['zamowienia']!==null?$one($c):null;
    }

    /* ===================== Pomocnicze ===================== */

    public static function channel($id){
        $all=self::all();
        return is_string($id)&&isset($all[$id])?$all[$id]:null;
    }
    private static function ids($ids){
        $out=[];
        foreach(is_array($ids)?$ids:[] as $v)if(is_numeric($v)&&(int)$v>0)$out[(int)$v]=true;
        $out=array_keys($out);
        sort($out);
        return array_slice($out,0,self::MAX_IDS);
    }
    private static function result($raw,$ids){
        if(!is_array($raw))return null;
        $known=array_flip($ids);
        $added=[];
        foreach(is_array($raw['dodane']??null)?$raw['dodane']:[] as $v)if(isset($known[(int)$v]))$added[(int)$v]=(int)$v;
        $skipped=[];
        foreach(is_array($raw['pominiete']??null)?$raw['pominiete']:[] as $pid=>$why)if(isset($known[(int)$pid])&&!isset($added[(int)$pid]))$skipped[(int)$pid]=self::text($why,200);
        return ['dodane'=>array_values($added),'pominiete'=>$skipped,'adres'=>self::admin_link($raw['adres']??'')];
    }
    private static function hash($ids){ return hash('sha256',implode(',',$ids)); }
    private static function preview_key($token){ return 'mgoms_ch_p_'.$token; }
    private static function call($cb,...$args){
        try{return call_user_func_array($cb,$args);}catch(Throwable $e){return null;}
    }
    private static function text($s,$max){
        $s=is_scalar($s)?trim(preg_replace('/\s+/u',' ',wp_strip_all_tags((string)$s))):'';
        return function_exists('mb_substr')?mb_substr($s,0,$max):substr($s,0,$max);
    }
    private static function color($c){
        return is_string($c)&&preg_match('/^#[0-9a-fA-F]{6}\z/',$c)?strtolower($c):null;
    }
    /** Ikona tylko z https albo z adresu tego sklepu (plik modułu). */
    private static function icon($u){
        return self::url($u);
    }
    /** Adres w panelu tego sklepu (1.3.4): ten sam host i schemat co admin_url() i ścieżka panelu; inaczej ''. Adres względny = względem panelu. */
    private static function admin_link($u){
        if(!is_string($u)||$u==='')return '';
        if(!preg_match('#^[a-z][a-z0-9+.-]*:|^//#i',$u))$u=admin_url(ltrim($u,'/'));
        $u=esc_url_raw($u,['https','http']);
        if($u==='')return '';
        $a=wp_parse_url(admin_url());
        $p=wp_parse_url($u);
        if(!is_array($a)||!is_array($p)||strtolower((string)($p['host']??''))!==strtolower((string)($a['host']??''))||($p['scheme']??'')!==($a['scheme']??'')||($p['port']??null)!==($a['port']??null))return '';
        if(isset($p['user'])||isset($p['pass']))return '';
        $path=(string)($p['path']??'');
        return strpos($path,(string)($a['path']??'/wp-admin/'))===0&&strpos($path,'..')===false?$u:'';
    }
    private static function url($u){
        if(!is_string($u)||$u==='')return '';
        $u=esc_url_raw($u,['https','http']);
        if($u==='')return '';
        $host=(string)wp_parse_url($u,PHP_URL_HOST);
        return wp_parse_url($u,PHP_URL_SCHEME)==='https'||$host===(string)wp_parse_url(home_url(),PHP_URL_HOST)?$u:'';
    }
}
