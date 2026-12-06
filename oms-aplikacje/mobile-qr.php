<?php
if(!defined('ABSPATH'))exit;

/**
 * Kod QR liczony na serwerze sklepu (łącznik 1.2.0, MG OMS Mobile): bez zewnętrznej usługi, bez biblioteki i bez JavaScriptu,
 * więc klucz telefonu nigdzie nie wychodzi. Tryb bajtowy, poziom korekcji M, wersje 1–20 (do 666 bajtów).
 * Algorytm według normy ISO/IEC 18004 (bloki korekcji, maski, kara za wzory). Sprawdzony przy budowie dekoderem ZXing
 * i dwoma niezależnymi dekoderami w przeglądzie 1.2.0 (wersje 1–20, granice pojemności); w testach łącznika nie ma dekodera,
 * więc każdą zmianę tego pliku trzeba sprawdzić dekoderem ponownie.
 */
final class MGOMS_Orders_Api_Qr {
    /** Poziom M: [kody korekcji na blok, bloki grupy 1, kody danych w bloku grupy 1, bloki grupy 2, kody danych w bloku grupy 2]. */
    const M=[1=>[10,1,16,0,0],[16,1,28,0,0],[26,1,44,0,0],[18,2,32,0,0],[24,2,43,0,0],[16,4,27,0,0],[18,4,31,0,0],[22,2,38,2,39],[22,3,36,2,37],[26,4,43,1,44],
        [30,1,50,4,51],[22,6,36,2,37],[22,8,37,1,38],[24,4,40,5,41],[24,5,41,5,42],[28,7,45,3,46],[28,10,46,1,47],[26,9,43,4,44],[26,3,44,11,45],[26,3,41,13,42]];

    /** Macierz modułów: tablica wierszy, w każdym true = ciemny. Null, gdy tekst jest za długi. */
    public static function matrix($text){
        $data=array_values(unpack('C*',(string)$text)?:[]);
        $len=count($data);
        foreach(self::M as $ver=>$b){
            $cap=($b[1]*$b[2]+$b[3]*$b[4])*8;
            if(4+($ver<10?8:16)+8*$len<=$cap)return self::build($ver,$data);
        }
        return null;
    }

    /** Obraz SVG (kwadraty 1×1 w siatce z ramką 4 modułów); $px = szerokość w pikselach. */
    public static function svg($text,$px=280){
        $m=self::matrix($text);
        if(!$m)return '';
        $n=count($m);
        $path='';
        foreach($m as $y=>$row)foreach($row as $x=>$dark)if($dark)$path.='M'.($x+4).' '.($y+4).'h1v1h-1z';
        $s=$n+8;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$s.' '.$s.'" width="'.(int)$px.'" height="'.(int)$px.'" shape-rendering="crispEdges" role="img"><rect width="'.$s.'" height="'.$s.'" fill="#fff"/><path fill="#000" d="'.$path.'"/></svg>';
    }

    private static function build($ver,$data){
        [$ec,$g1,$d1,$g2,$d2]=self::M[$ver];
        $total=$g1*$d1+$g2*$d2;
        // Strumień bitów: tryb bajtowy (0100), długość, dane, terminator, wyrównanie do bajtu, bajty wypełnienia.
        $bits=[];
        $put=static function($val,$n)use(&$bits){for($i=$n-1;$i>=0;$i--)$bits[]=($val>>$i)&1;};
        $put(4,4);
        $put(count($data),$ver<10?8:16);
        foreach($data as $byte)$put($byte,8);
        $put(0,min(4,$total*8-count($bits)));
        while(count($bits)%8)$bits[]=0;
        $cw=[];
        foreach(array_chunk($bits,8) as $chunk)$cw[]=(int)bindec(implode('',$chunk));
        for($pad=0xEC;count($cw)<$total;$pad^=0xEC^0x11)$cw[]=$pad;
        // Bloki i korekcja Reeda-Solomona, potem przeplot: najpierw dane, potem kody korekcji.
        $div=self::rs_divisor($ec);
        $blocks=[];
        $pos=0;
        for($i=0;$i<$g1+$g2;$i++){
            $n=$i<$g1?$d1:$d2;
            $d=array_slice($cw,$pos,$n);
            $pos+=$n;
            $blocks[]=[$d,self::rs_remainder($d,$div)];
        }
        $out=[];
        for($i=0;$i<max($d1,$d2);$i++)foreach($blocks as $b)if(isset($b[0][$i]))$out[]=$b[0][$i];
        for($i=0;$i<$ec;$i++)foreach($blocks as $b)$out[]=$b[1][$i];
        $size=$ver*4+17;
        $mod=array_fill(0,$size,array_fill(0,$size,false));
        $fun=$mod;
        self::function_patterns($ver,$size,$mod,$fun);
        // Dane wężykiem od prawego dolnego rogu, dwie kolumny naraz, z pominięciem kolumny 6 (linia czasowa).
        $i=0;
        $nbits=count($out)*8;
        for($right=$size-1;$right>=1;$right-=2){
            if($right===6)$right=5;
            for($vert=0;$vert<$size;$vert++){
                for($j=0;$j<2;$j++){
                    $x=$right-$j;
                    $y=(($right+1)&2)===0?$size-1-$vert:$vert;
                    if(!$fun[$y][$x]&&$i<$nbits){
                        $mod[$y][$x]=(($out[$i>>3]>>(7-($i&7)))&1)===1;
                        $i++;
                    }
                }
            }
        }
        // Maska z najmniejszą karą (czytelność dla aparatu).
        $best=null;
        $best_score=PHP_INT_MAX;
        for($mask=0;$mask<8;$mask++){
            $m=self::apply_mask($mod,$fun,$mask,$size);
            self::format_bits($m,$mask,$size);
            $score=self::penalty($m,$size);
            if($score<$best_score){$best_score=$score;$best=$m;}
        }
        return $best;
    }

    private static function set(&$mod,&$fun,$x,$y,$dark){$mod[$y][$x]=(bool)$dark;$fun[$y][$x]=true;}

    private static function function_patterns($ver,$size,&$mod,&$fun){
        for($i=0;$i<$size;$i++){self::set($mod,$fun,6,$i,$i%2===0);self::set($mod,$fun,$i,6,$i%2===0);}
        foreach([[3,3],[$size-4,3],[3,$size-4]] as [$cx,$cy]){
            for($dy=-4;$dy<=4;$dy++)for($dx=-4;$dx<=4;$dx++){
                $x=$cx+$dx;$y=$cy+$dy;
                if($x<0||$y<0||$x>=$size||$y>=$size)continue;
                $d=max(abs($dx),abs($dy));
                self::set($mod,$fun,$x,$y,$d!==2&&$d!==4);
            }
        }
        $pos=self::align_positions($ver,$size);
        $n=count($pos);
        for($i=0;$i<$n;$i++)for($j=0;$j<$n;$j++){
            if(($i===0&&$j===0)||($i===0&&$j===$n-1)||($i===$n-1&&$j===0))continue;
            for($dy=-2;$dy<=2;$dy++)for($dx=-2;$dx<=2;$dx++)self::set($mod,$fun,$pos[$i]+$dx,$pos[$j]+$dy,max(abs($dx),abs($dy))!==1);
        }
        // Miejsce na informację o formacie (wypełniane po wyborze maski) i stały ciemny moduł.
        for($i=0;$i<9;$i++){$fun[8][$i]=true;$fun[$i][8]=true;}
        for($i=0;$i<8;$i++){$fun[8][$size-1-$i]=true;$fun[$size-1-$i][8]=true;}
        self::set($mod,$fun,8,$size-8,true);
        if($ver>=7){
            $rem=$ver;
            for($i=0;$i<12;$i++)$rem=($rem<<1)^(($rem>>11)*0x1F25);
            $bits=$ver<<12|$rem;
            for($i=0;$i<18;$i++){
                $bit=($bits>>$i)&1;
                $a=$size-11+$i%3;
                $b=intdiv($i,3);
                self::set($mod,$fun,$a,$b,$bit);
                self::set($mod,$fun,$b,$a,$bit);
            }
        }
    }

    private static function align_positions($ver,$size){
        if($ver===1)return [];
        $num=intdiv($ver,7)+2;
        $step=intdiv($ver*8+$num*3+5,$num*4-4)*2;
        $out=[];
        for($i=0,$pos=$size-7;$i<$num-1;$i++,$pos-=$step)array_unshift($out,$pos);
        array_unshift($out,6);
        return $out;
    }

    private static function format_bits(&$m,$mask,$size){
        $data=(0<<3)|$mask; // poziom M = 00
        $rem=$data;
        for($i=0;$i<10;$i++)$rem=($rem<<1)^(($rem>>9)*0x537);
        $bits=(($data<<10)|$rem)^0x5412;
        $bit=static fn($i)=>(($bits>>$i)&1)===1;
        for($i=0;$i<=5;$i++)$m[$i][8]=$bit($i);
        $m[7][8]=$bit(6);
        $m[8][8]=$bit(7);
        $m[8][7]=$bit(8);
        for($i=9;$i<15;$i++)$m[8][14-$i]=$bit($i);
        for($i=0;$i<8;$i++)$m[8][$size-1-$i]=$bit($i);
        for($i=8;$i<15;$i++)$m[$size-15+$i][8]=$bit($i);
        $m[$size-8][8]=true;
    }

    private static function apply_mask($mod,$fun,$mask,$size){
        for($y=0;$y<$size;$y++)for($x=0;$x<$size;$x++){
            if($fun[$y][$x])continue;
            switch($mask){
                case 0:$inv=($x+$y)%2===0;break;
                case 1:$inv=$y%2===0;break;
                case 2:$inv=$x%3===0;break;
                case 3:$inv=($x+$y)%3===0;break;
                case 4:$inv=(intdiv($x,3)+intdiv($y,2))%2===0;break;
                case 5:$inv=($x*$y)%2+($x*$y)%3===0;break;
                case 6:$inv=(($x*$y)%2+($x*$y)%3)%2===0;break;
                default:$inv=(($x+$y)%2+($x*$y)%3)%2===0;
            }
            if($inv)$mod[$y][$x]=!$mod[$y][$x];
        }
        return $mod;
    }

    /** Kara za wzory utrudniające odczyt (ciągi, bloki 2×2, wzór podobny do znacznika, proporcja ciemnych). */
    private static function penalty($m,$size){
        $score=0;
        $dark=0;
        for($pass=0;$pass<2;$pass++){
            for($a=0;$a<$size;$a++){
                $run=0;$prev=null;$line=[];
                for($b=0;$b<$size;$b++){
                    $v=$pass===0?$m[$a][$b]:$m[$b][$a];
                    $line[]=$v?1:0;
                    if($v===$prev){$run++;if($run===5)$score+=3;elseif($run>5)$score++;}
                    else{$run=1;$prev=$v;}
                }
                $s=implode('',$line);
                $score+=40*(substr_count($s,'10111010000')+substr_count($s,'00001011101'));
            }
        }
        for($y=0;$y<$size;$y++)for($x=0;$x<$size;$x++){
            if($m[$y][$x])$dark++;
            if($x<$size-1&&$y<$size-1&&$m[$y][$x]===$m[$y][$x+1]&&$m[$y][$x]===$m[$y+1][$x]&&$m[$y][$x]===$m[$y+1][$x+1])$score+=3;
        }
        $total=$size*$size;
        $k=intdiv(abs($dark*20-$total*10)+$total-1,$total)-1;
        return $score+max(0,$k)*10;
    }

    private static function gf_mul($x,$y){
        $z=0;
        for($i=7;$i>=0;$i--){
            $z=(($z<<1)^(($z>>7)*0x11D))&0xFF;
            $z^=(($y>>$i)&1)*$x;
        }
        return $z;
    }

    private static function rs_divisor($degree){
        $r=array_fill(0,$degree,0);
        $r[$degree-1]=1;
        $root=1;
        for($i=0;$i<$degree;$i++){
            for($j=0;$j<$degree;$j++){
                $r[$j]=self::gf_mul($r[$j],$root);
                if($j+1<$degree)$r[$j]^=$r[$j+1];
            }
            $root=self::gf_mul($root,0x02);
        }
        return $r;
    }

    private static function rs_remainder($data,$div){
        $r=array_fill(0,count($div),0);
        foreach($data as $b){
            $f=$b^array_shift($r);
            $r[]=0;
            foreach($div as $i=>$c)$r[$i]^=self::gf_mul($c,$f);
        }
        return $r;
    }
}
