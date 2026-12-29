<?php
use SDD\{AIImport,AIPrices,Policy,PriceUpdates,Writer};
if (!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_recovery_qa'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Dedicated disposable scheduler fixture only');
wp_set_current_user(1);
$mode=getenv('SDD_SCHEDULER_TEST_PHASE');
if ($mode==='prepare') {
    AIImport::install();Policy::updateSettings(['write_stop'=>false,'local_ack'=>true]);update_option('woocommerce_currency','THB');update_option('woocommerce_calc_taxes','no');
    update_option('sdd_cache_settings',['capture_enabled'=>false,'dispatch_enabled'=>false]);
    $p=new WC_Product_Simple();$p->set_name('Actual scheduler test');$p->set_sku('scheduler-'.wp_generate_uuid4());$p->set_regular_price('1000');$p->save();
    WC()->initialize_session();WC()->initialize_cart();WC()->cart->empty_cart();WC()->cart->add_to_cart($p->get_id(),2);WC()->cart->calculate_totals();
    $cartSession=new WC_Cart_Session(WC()->cart);$savedCart=$cartSession->get_cart_for_session();
    if ((int)WC()->cart->get_subtotal()!==2000) throw new RuntimeException('Fixture cart before price update is incorrect');
    $row=AIPrices::row(['sku'=>$p->get_sku(),'price'=>'1200','kind'=>'fixed'],[],0);$draft=['id'=>wp_generate_uuid4(),'revision'=>1,'name'=>'Scheduler integration','state'=>'review','actor'=>1,'mode'=>'regular','rows'=>[$row]];
    AIPrices::edit($draft,0,['product'=>$p->get_id(),'price'=>'1200','review'=>true]);
    $input=['execution'=>'immediate'];$preview=PriceUpdates::preview($draft,$input);if(is_wp_error($preview))throw new RuntimeException($preview->get_error_message());
    $job=PriceUpdates::submit($draft,$input+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true,'exclude_ack'=>true]);if(is_wp_error($job))throw new RuntimeException($job->get_error_message());
    if(Writer::fresh($p->get_id())->get_regular_price()!=='1000'||!as_next_scheduled_action('sdd_price_update_execute',[$job['id']],'sdd-price'))throw new RuntimeException('Job was not durably queued before worker execution');
    update_option('sdd_scheduler_qa_fixture',['job'=>$job['id'],'product'=>$p->get_id(),'cart'=>$savedCart],false);echo 'PASS immediate intent persisted and scheduled; no price write before worker'.PHP_EOL;
} elseif($mode==='verify') {
    $fixture=get_option('sdd_scheduler_qa_fixture');if(!$fixture)throw new RuntimeException('Prepare fixture first');
    $job=PriceUpdates::detail($fixture['job']);if(is_wp_error($job))throw new RuntimeException($job->get_error_message());
    if($job['state']!=='completed'||($job['counts']['applied']??0)!==1||Writer::fresh($fixture['product'])->get_regular_price()!=='1200')throw new RuntimeException('Scheduler did not execute approved intent');
    global $wpdb;$count=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.SDD\Schema::table('events').' WHERE operation_id=%s AND field=%s',$job['items'][0]['operation_id'],'regular_price'));
    if($count!==1)throw new RuntimeException('Expected exactly one canonical mutation');
    echo 'PASS independent Action Scheduler process committed one WooCommerce mutation'.PHP_EOL;
    WC()->initialize_session();WC()->initialize_cart();WC()->session->set('cart',$fixture['cart']);
    $cartSession=new WC_Cart_Session(WC()->cart);$cartSession->get_cart_from_session();WC()->cart->calculate_totals();
    if ((int)WC()->cart->get_subtotal()!==2400)throw new RuntimeException('Existing WooCommerce cart did not reprice');
    echo 'PASS existing cart session recalculates updated authoritative WooCommerce price'.PHP_EOL;
} else throw new RuntimeException('Use prepare or verify');
