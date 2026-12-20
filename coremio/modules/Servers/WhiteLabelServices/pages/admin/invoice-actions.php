<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

// Both entry points post to the same permission-checked finance actions.
$canManageInvoices=$this->allowed('finance');
$invoiceActions=static function(array $bill,bool $quick=false) use ($canManageInvoices,$currency,$data,$start,$end,$e,$money,$note,$ui,$icon) {
    if (!$canManageInvoices) return;
    $id=(int)$bill['id'];
    $start(['invoice_id'=>$id],'wd-download');
    $end('pdf');
    if (strtolower((string)($bill['status'] ?? ''))!=='unpaid') return;

    if ($quick) echo '<h3>'.$icon('link').$ui('Ödeme bağlantısı','Payment link').'</h3>';
    $start(['invoice_id'=>$id],'wd-action');
    $end($quick ? 'link' : ['link','revoke']);

    try { $code=Lifecycle::billingCurrency($bill); }
    catch (\RuntimeException) { $code=null; }
    $due=AdminReport::outstanding($bill);
    $credit=$data['balance']['acc_credit'] ?? null;
    if ($due===null || $due<=0 || !$code || $currency!==$code || !is_numeric($credit) || (float)$credit<$due) {
        $note('payment_hold');
        return;
    }
    if ($quick) {
        echo '<h3>'.$icon('finance').$ui('Bakiye ile ödeme','Wallet payment').'</h3>'
            .'<button type="button" class="wls-btn wls-btn-secondary" data-reveal-invoice>'.$icon('eye')
            .$ui('Tutarı göster','Show amount').'</button>';
    }
    $start(['invoice_ref'=>$id.'-'.$code,'amount'=>number_format($due,2,'.','')],'wd-action wo-pay');
    echo '<strong>#'.$id.' · '.$e($money($due,$code)).'</strong>';
    $end('pay');
};
