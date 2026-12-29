<?php
use SDD\Writer;
if (!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_test'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Disposable offline sdd_test only');
$directory=getenv('SDD_PRICE_LOAD_COORDINATION')?:'';
if (!$directory||!is_dir($directory)) throw new RuntimeException('Supply an existing temporary coordination directory');
$deadline=microtime(true)+180;
while(!is_file($directory.'/products.json')&&microtime(true)<$deadline) usleep(100000);
if (!is_file($directory.'/products.json')) throw new RuntimeException('Price load products unavailable');
$products=json_decode(file_get_contents($directory.'/products.json'),true,512,JSON_THROW_ON_ERROR);
if (!$products||count($products)>500) throw new RuntimeException('Invalid products fixture');
wp_set_current_user(0);
WC()->initialize_session();WC()->initialize_cart();
function verifyCheckout(int $id):array {
    // Each iteration represents a new HTTP checkout request. The CLI process is
    // persistent, so clear WordPress's request-local cache before loading products.
    wp_cache_flush_runtime();
    WC()->cart->empty_cart();
    WC()->session->set('order_awaiting_payment',null);
    if (!WC()->cart->add_to_cart($id,1)) throw new RuntimeException('Cannot add Local fixture to cart');
    WC()->cart->calculate_totals();
    $subtotal=WC()->cart->get_subtotal();
    if (!in_array((int)$subtotal,[1000,1200],true)) throw new RuntimeException('Unexpected checkout subtotal '.$subtotal);
    $orderId=WC()->checkout()->create_order(['payment_method'=>'','billing_email'=>'checkout-load@example.test','billing_first_name'=>'Fixture','billing_last_name'=>'Only']);
    if (is_wp_error($orderId)) throw new RuntimeException($orderId->get_error_message());
    $order=wc_get_order($orderId);
    if (!$order||count($order->get_items())!==1||(int)$order->get_subtotal()!==(int)$subtotal) throw new RuntimeException('Checkout order does not preserve reviewed cart subtotal');
    return [$orderId,(int)$subtotal];
}
$orders=[];$observed=[];
$orders[]=verifyCheckout($products[0]);$observed[$orders[0][1]]=1;
file_put_contents($directory.'/checkout-ready','ready');
$start=microtime(true);$index=0;
while(!is_file($directory.'/price-load-complete')&&microtime(true)-$start<180) {
    // Repeat checkout on the same market-facing identities throughout the price transitions.
    $product=$products[$index%count($products)];
    $snapshot=verifyCheckout($product);$orders[]=$snapshot;$observed[$snapshot[1]]=($observed[$snapshot[1]]??0)+1;
    $index+=11;
    usleep(200000);
}
if (!is_file($directory.'/price-load-complete')) throw new RuntimeException('Price load did not finish');
$fresh=verifyCheckout($products[0]);$orders[]=$fresh;$observed[$fresh[1]]=($observed[$fresh[1]]??0)+1;
if ($fresh[1]!==1200||Writer::fresh($products[0])->get_regular_price()!=='1200'||count($orders)<3) throw new RuntimeException('Concurrent checkout fixture did not span price transition: '.json_encode(['final_subtotal'=>$fresh[1],'orders'=>count($orders),'observed'=>$observed]));
foreach ($orders as [$orderId,$subtotal]) {
    $order=wc_get_order($orderId);
    if (!$order||(int)$order->get_subtotal()!==$subtotal) throw new RuntimeException('Historical checkout order changed');
}
echo 'PASS real WooCommerce checkout created '.count($orders).' orders; observed old/new subtotals '.json_encode($observed).'; all order snapshots retained'.PHP_EOL;
