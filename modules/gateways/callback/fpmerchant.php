<?php
use WHMCS\Database\Capsule;
require_once __DIR__.'/../../../init.php';
require_once ROOTDIR.'/includes/gatewayfunctions.php';
require_once ROOTDIR.'/includes/invoicefunctions.php';
require_once dirname(__DIR__).'/fpmerchant/api.php';
$gatewayName=defined('FRIDAYPAY_UNIFIED_CALLBACK') ? 'fridaypay' : 'fpmerchant';
$config=getGatewayVariables($gatewayName);
$key=$config['apiKey']??'';
try{$event=FridayMerchantApi::event(file_get_contents('php://input'),$key,$_SERVER['HTTP_X_FRIDAYPAY_SIGNATURE']??'');}
catch(Throwable $e){http_response_code(403);exit;}
$ref=$event['order_ref'];$id=(int)substr(strrchr($ref,'-')?:'',1);
if(!$id || $ref!==FridayMerchantApi::ref('whmcs',\WHMCS\Config\Setting::getValue('SystemURL'),$id)){http_response_code(422);exit;}
$db=Capsule::connection();
$lock=hash('sha256','whmcs/'.$ref);
if((int)$db->selectOne('SELECT GET_LOCK(?,5) AS n',[$lock])->n!==1){http_response_code(503);exit;}
try{
    $p=FridayMerchantApi::call($key,'verify',['order_ref'=>$ref]);
    $fd=$p['display_invoice_number'];
    if(($event['display_invoice_number']??null)!==$fd) throw new RuntimeException();
    if($p['status']==='paid'){
        $existing=Capsule::table('tblaccounts')->where('gateway',$gatewayName)->where('transid',$fd)->first();
        if($existing){
            if((int)$existing->invoiceid!==$id || !FridayMerchantApi::sameAmount(number_format((float)$existing->amountin,2,'.',''),$p['amount'])) throw new RuntimeException();
        }else{
            $inv=localAPI('GetInvoice',['invoiceid'=>$id]);
            $currency=Capsule::table('tblclients')->join('tblcurrencies','tblcurrencies.id','=','tblclients.currency')->where('tblclients.id',$inv['userid']??0)->value('tblcurrencies.code');
            if(($inv['result']??null)!=='success' || ($inv['status']??null)!=='Unpaid' || ($inv['paymentmethod']??null)!==$gatewayName || $currency!=='BDT' || !FridayMerchantApi::sameAmount($inv['balance'],$p['amount'])) throw new RuntimeException();
            addInvoicePayment($id,$fd,$p['amount'],0,$gatewayName);
            if(!Capsule::table('tblaccounts')->where(['gateway'=>$gatewayName,'transid'=>$fd,'invoiceid'=>$id])->exists()) throw new RuntimeException();
        }
    }
    echo 'OK';
}catch(Throwable $e){http_response_code(503);}finally{$db->selectOne('SELECT RELEASE_LOCK(?)',[$lock]);}

