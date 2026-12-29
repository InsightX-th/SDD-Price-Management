<?php
use SDD\{AIImport,AIPrices,Policy,PriceUpdates,Writer};
if(!defined('WP_CLI')||!WP_CLI||wp_get_environment_type()!=='local'||DB_NAME!=='sdd_migration_qa'||!DISABLE_WP_CRON||!WP_HTTP_BLOCK_EXTERNAL)throw new RuntimeException('Dedicated Local baseline migration fixture only');
function migrationCheck($condition,string $name):void {if(!$condition)throw new RuntimeException($name);echo "PASS $name\n";}
function migrationValue($value){if(is_wp_error($value))throw new RuntimeException($value->get_error_message());return $value;}
wp_set_current_user(1);
$phase=getenv('SDD_MIGRATION_PHASE');
if ($phase==='baseline') {
    migrationCheck(!class_exists(PriceUpdates::class),'actual baseline code before scheduled-price feature');
    AIImport::install();Policy::updateSettings(['write_stop'=>false,'local_ack'=>true,'confirmation_mode'=>'always']);
    $p=new WC_Product_Simple();$p->set_name('Migration fixture');$p->set_sku('migration-fixture-'.wp_generate_uuid4());$p->set_regular_price('1000');$p->set_sale_price('800');$p->save();
    $order=wc_create_order();$order->add_product($p,2);$order->calculate_totals();
    $d=['id'=>wp_generate_uuid4(),'revision'=>1,'actor'=>1,'mode'=>'regular','name'=>'Legacy draft','state'=>'review','rows'=>[AIPrices::row(['sku'=>$p->get_sku(),'price'=>'1200','kind'=>'fixed'],[],0)],'expires'=>time()+3600];
    AIPrices::edit($d,0,['product'=>$p->get_id(),'price'=>'1200','review'=>true]);migrationCheck($d['rows'][0]['state']==='reviewed','legacy reviewed draft created using baseline');
    $store=new ReflectionMethod(AIImport::class,'store');$store->invoke(null,$d,'draft',$d);
    update_option('sdd_actual_migration_fixture',['product'=>$p->get_id(),'order'=>$order->get_id(),'order_total'=>$order->get_total(),'draft'=>$d['id']],false);
} elseif($phase==='upgrade') {
    migrationCheck(class_exists(PriceUpdates::class)&&!PriceUpdates::ready(),'new code loaded on baseline database with no price-update schema');
    AIImport::install();$fixture=get_option('sdd_actual_migration_fixture');
    $p=Writer::fresh($fixture['product']);
    migrationCheck(PriceUpdates::ready()&&$p->get_regular_price()==='1000'&&$p->get_sale_price()==='800'&&wc_get_order($fixture['order'])->get_total()===$fixture['order_total'],'actual baseline migration preserves canonical product and historical order');
    $r=new WP_REST_Request('GET','/sdd/v1/ai/imports/'.$fixture['draft']);$r->set_url_params(['job'=>$fixture['draft']]);
    $legacy=migrationValue(AIImport::handle($r));migrationCheck($legacy['rows'][0]['state']==='reviewed','legacy reviewed draft remains accessible');
    $d=['id'=>wp_generate_uuid4(),'revision'=>1,'actor'=>1,'mode'=>'regular','name'=>'Post-migration schedule','state'=>'review','rows'=>[AIPrices::row(['sku'=>$p->get_sku(),'price'=>'1200','kind'=>'fixed'],[],0)],'expires'=>time()+3600];
    AIPrices::edit($d,0,['product'=>$p->get_id(),'price'=>'1200','review'=>true]);
    $input=['execution'=>'immediate'];$preview=migrationValue(PriceUpdates::preview($d,$input));$job=migrationValue(PriceUpdates::submit($d,$input+['hash'=>$preview['hash'],'confirmed'=>true,'warning_ack'=>true]));
    update_option('sdd_actual_migration_fixture',array_merge($fixture,['job'=>$job['id']]),false);
    migrationCheck(Writer::fresh($p->get_id())->get_regular_price()==='1000'&&$job['state']==='scheduled','durable approved intent survives process boundary after actual upgrade');
} elseif($phase==='restart') {
    $fixture=get_option('sdd_actual_migration_fixture');AIImport::install();PriceUpdates::work($fixture['job']);PriceUpdates::work($fixture['job']);
    $job=migrationValue(PriceUpdates::detail($fixture['job']));
    migrationCheck(Writer::fresh($fixture['product'])->get_regular_price()==='1200'&&Writer::fresh($fixture['product'])->get_sale_price()==='800'&&$job['counts']['applied']===1&&wc_get_order($fixture['order'])->get_total()===$fixture['order_total'],'restarted worker commits approved job once after actual migration; existing permanent sale/order preserved');
} else throw new RuntimeException('Use baseline, upgrade or restart');
