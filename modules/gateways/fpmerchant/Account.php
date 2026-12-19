<?php
final class FridayPayAccount {
    public static function type($key) {
        if (!is_string($key) || $key === '') throw new RuntimeException('FridayPay API key required');
        $request = curl_init('https://fridaydizital.com/api/fridaypay/v1/account');
        curl_setopt_array($request, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
            CURLOPT_HTTPHEADER=>['Accept: application/json','X-FRIDAYPAY-API-KEY: '.$key]]);
        $body = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);
        $type = json_decode((string)$body,true)['account_type'] ?? null;
        if ($status !== 200 || !in_array($type,['company','merchant'],true)) throw new RuntimeException('FridayPay account unavailable');
        return $type;
    }
}
