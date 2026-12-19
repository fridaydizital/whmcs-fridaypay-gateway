<?php
final class FridayMerchantApi {
    public static function ref($system,$url,$id) {
        return $system.'-'.substr(hash('sha256',strtolower(rtrim($url,'/'))),0,18).'-'.(int)$id;
    }
    public static function call($key,$operation,$payload) {
        if (!$key || !in_array($operation,['checkout','verify'],true)) throw new RuntimeException('Missing merchant configuration');
        $c=curl_init('https://fridaydizital.com/api/fridaypay/v1/'.$operation);
        curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>15,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','X-FRIDAYPAY-API-KEY: '.$key],CURLOPT_POSTFIELDS=>json_encode($payload)]);
        $reply=json_decode((string)curl_exec($c),true);
        $code=curl_getinfo($c,CURLINFO_RESPONSE_CODE);curl_close($c);
        if($code!==200 || !is_array($reply) || ($reply['order_ref']??null)!==$payload['order_ref'] || ($reply['currency']??null)!=='BDT'
            || !preg_match('/^FD-[0-9]{4}-[0-9]{6}$/D',$reply['display_invoice_number']??'')
            || !preg_match('~^https://fridaydizital\.com/fridaypay/checkout/[a-f0-9-]{36}$~D',$reply['payment_url']??'')) throw new RuntimeException('Merchant API unavailable');
        return $reply;
    }
    public static function event($raw,$key,$signature) {
        if(!$key || !is_string($signature) || !hash_equals(hash_hmac('sha256',$raw,hash('sha256',$key)),$signature)) throw new UnexpectedValueException('Invalid signature');
        $event=json_decode($raw,true);
        if(!is_array($event) || !is_string($event['order_ref']??null)) throw new UnexpectedValueException('Invalid event');
        return $event;
    }
    public static function sameAmount($a,$b) {
        foreach([$a,$b] as $value) if(!is_numeric($value) || !preg_match('/^\d+(\.\d{1,2})?$/D',(string)$value)) return false;
        return number_format((float)$a,2,'.','')===number_format((float)$b,2,'.','');
    }
}
