<?php
class BankCodeMap {
    public static function canonicalBanks(array $perProviderBanks): array {
        $seen=[]; $out=[];
        foreach($perProviderBanks as $pid=>$list) foreach($list as $b) {
            $code=(string)($b['code']??''); if($code==='') continue;
            if(!isset($seen[$code])) { $seen[$code]=true; $out[]=['code'=>$code,'name'=>$b['name'],'providers'=>[$pid]]; }
            else { foreach($out as &$o) if($o['code']===$code && !in_array($pid,$o['providers'],true)) $o['providers'][]=$pid; }
        }
        usort($out,fn($a,$b)=>strcmp($a['name'],$b['name']));
        return $out;
    }
}
