<?php
declare(strict_types=1);
namespace SDD;

final class AIPrices {
    private static function product(int $id):array {
        if (!$id||!PriceAccess::product($id)||!($p=Writer::fresh($id))) return [];
        $bundle=Policy::bundlePriceMode($p);
        if (!$bundle&&!$p->is_type(['simple','variation'])) return [];
        $item=['id'=>$id,'name'=>$p->get_name(),'sku'=>$p->get_sku(),'current'=>$p->get_price($bundle?'edit':'view'),
            'base'=>TemporarySales::snapshot($p),'blocked'=>TemporarySales::openPlan($id)];
        if ($bundle) $item['bundle']=$bundle;
        return $item;
    }
    private static function candidate(int $id):array {
        $item=self::product($id);
        if (!$item) return [];
        $product=wc_get_product($id);
        $item['variation']=$product && $product->is_type('variation')?wp_strip_all_tags(wc_get_formatted_variation($product,true,true)):'';
        return $item;
    }
    public static function search(string $q,int $page=1,int $limit=40):array {
        global $wpdb;
        $q=trim(mb_substr($q,0,100));
        if ($q==='') return ['items'=>[],'more'=>false];
        $id=preg_match('/^#?[1-9][0-9]*$/D',$q)?(int)ltrim($q,'#'):0;
        $conditions=[];$args=[$id,$id];
        $parts=preg_split('/[\s\-\/]+/u',$q,-1,PREG_SPLIT_NO_EMPTY);
        if (!$parts) return ['items'=>[],'more'=>false];
        $lookup=$wpdb->prefix.'wc_product_meta_lookup';
        foreach ($parts as $part) {
            $like='%'.$wpdb->esc_like($part).'%';
            $conditions[]='(p.post_title LIKE %s OR parent.post_title LIKE %s OR l.sku LIKE %s OR pl.sku LIKE %s)';
            array_push($args,$like,$like,$like,$like);
        }
        $where=implode(' AND ',$conditions);
        $scope='';$scopeArgs=[];
        if (!current_user_can('edit_others_products')) {
            $scope=" AND p.post_author=%d AND (p.post_type<>'product_variation' OR parent.post_author=%d)";
            $scopeArgs=[get_current_user_id(),get_current_user_id()];
        }
        $offset=(max(1,min(10000,$page))-1)*$limit;
        $sql="SELECT p.ID FROM $wpdb->posts p
              LEFT JOIN $wpdb->posts parent ON parent.ID=p.post_parent AND p.post_type='product_variation'
              LEFT JOIN $lookup l ON l.product_id=p.ID LEFT JOIN $lookup pl ON pl.product_id=parent.ID
              WHERE p.post_type IN ('product','product_variation') AND p.post_status='publish'
              AND (p.ID=%d OR parent.ID=%d OR ($where))$scope
              ORDER BY (p.ID=%d) DESC,(l.sku=%s) DESC,(p.post_title=%s) DESC,
                (p.post_title LIKE %s) DESC,p.ID LIMIT %d OFFSET %d";
        $prefix=$wpdb->esc_like($q).'%';
        $ids=$wpdb->get_col($wpdb->prepare($sql,array_merge($args,$scopeArgs,[$id,$q,$q,$prefix,$limit+1,$offset])));
        if ($wpdb->last_error) throw new \RuntimeException('ค้นหาไม่สำเร็จ กรุณาลองอีกครั้ง');
        $items=[];
        foreach(array_slice($ids,0,$limit) as $candidate){
            $item=self::candidate((int)$candidate);
            if (!$item) continue;
            $items[]=$item;
        }
        return ['items'=>$items,'more'=>count($ids)>$limit];
    }
    public static function needsConfirmation(array $row):bool {
        return in_array($row['kind']??'',['gift','conditional','bundle'],true);
    }
    public static function suggestions(array $job,int $offset):array {
        $matches=[];$models=[];
        foreach (array_slice($job['rows'],$offset,50,true) as $index=>$row) {
            if ($row['state']!=='draft'||!empty($row['product']['id'])) continue;
            $model=($row['model']??'')?:($row['sku']??'');
            if ($model==='') continue;
            if (!isset($models[$model])) {
                $ids=TemporarySales::modelMatches($model,PriceAccess::manage());
                $models[$model]=array_values(array_filter(array_map([self::class,'candidate'],$ids)));
                if (!$models[$model]) $models[$model]=self::search($model,1,2)['items'];
            }
            $matches[$index]=$models[$model];
        }
        return ['matches'=>$matches,'next'=>$offset+50<count($job['rows'])?$offset+50:null];
    }
    private static function price(string $raw):string {
        $s=trim($raw);
        if (str_starts_with($s,'฿')) $s=trim(mb_substr($s,1));
        return preg_match('/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.0{1,2})?$/D',$s)?str_replace(',','',explode('.',$s)[0]):$s;
    }
    private static function date(string $v,bool $end):string {
        if (!preg_match('/^(\d{4})-(\d\d-\d\d)(?:[T ](\d\d:\d\d))?$/D',$v,$m)) return '';
        return ((int)$m[1]>2400?(int)$m[1]-543:$m[1]).'-'.$m[2].'T'.($m[3]??($end?'23:59':'00:00'));
    }
    private static function discountMismatch(string $regular,string $price,string $discount):bool {
        if (!Policy::integer($regular)||$regular==='0'||!Policy::integer($price)||!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D',$discount,$parts)) return false;
        $basisPoints=(int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
        if ($basisPoints>10000) return true;
        $amount=(int)$regular;$rest=($amount%10000)*$basisPoints;
        $whole=intdiv($amount,10000)*$basisPoints+intdiv($rest,10000);
        $difference=$amount-$whole-(int)$price;
        return abs($difference)>2||abs($difference*10000-($rest%10000))>10000;
    }
    public static function row(array $data,array $src,int $page):array {
        $text=fn($k)=>mb_substr(sanitize_text_field((string)($data[$k]??'')),0,200);
        $sku=$text('sku');$model=$text('model');$brand=$text('brand');
        $line=(int)($data['row']??0);$col=(int)($data['column']??0);
        $warning=$text('warning');
        $sourceSkuVerified=!isset($src['cells'])||in_array($sku,array_map(static fn($cell)=>trim((string)$cell),$src['cells'][$line]??[]),true);
        $ids=$sku!==''&&$sourceSkuVerified?Catalog::skuMatches($sku,PriceAccess::manage()):[];
        $method='SKU';
        if ($sku!==''&&!$ids) {
            $warning.=$sourceSkuVerified?' ไม่พบ SKU กรุณาเลือกสินค้าที่ถูกต้องด้วยตนเอง':' ไม่พบ SKU ที่ AI ระบุในแถวเอกสาร กรุณาตรวจสอบและเลือกสินค้า';
        }
        if ($sku===''&&$model!=='') {
            $ids=TemporarySales::modelMatches($model,PriceAccess::manage());
            $method='รุ่นใกล้เคียง ตรวจรหัสและรุ่นย่อย';
        }
        $product=count($ids)===1?self::product((int)$ids[0]):[];
        $ai=$text('price');$price=self::price($ai);
        $kind=$text('kind');
        if (isset($src['cells'])) {
            $cell=$src['cells'][$line][$col-1]??null;
            if ($cell===null) {$warning.=' ระบุเซลล์ราคาไม่ได้ กรุณาระบุราคาจากเอกสาร';$line=$col=0;$price='';}
            elseif (self::price($cell)!==$price) {$warning.=' ราคา AI ต่างจากเซลล์ กรุณาตรวจสอบ';$price=self::price($cell);}
        }
        $box=$data['bbox']??null;
        if (!is_array($box)||!array_is_list($box)||count($box)!==4||count(array_filter($box,'is_numeric'))!==4||
            min($box)<0||$box[2]<=0||$box[3]<=0||$box[0]+$box[2]>1||$box[1]+$box[3]>1) $box=null;
        if (isset($src['ocr'])) {
            $box=null;
            $warning.=($src['text_source']??'')==='pdf_text'?' ข้อความ PDF · เทียบรุ่นและตัวเลขกับภาพจริงก่อนยืนยัน':' OCR · เทียบรุ่นและตัวเลขกับภาพจริงก่อนยืนยัน';
            if ($price!=='' && !str_contains(str_replace(',','',$src['ocr']),$price)) $warning.=' · ไม่พบตัวเลขราคานี้ในข้อความ OCR';
        }
        $regular=self::price($text('regular'));$discount=$text('discount');
        if (self::discountMismatch($regular,$price,$discount)) $warning.=' ราคากับส่วนลดไม่ตรงกัน';
        $restricted=self::needsConfirmation($data);
        if (!$restricted&&$kind!=='fixed') $warning.=' ตรวจเงื่อนไขและช่องทางขาย';
        return compact('page','sku','model','brand','ai','price','product','kind','line','col','box','warning','method')+
            ['origin'=>match($src['structured_method']??''){'retail_pdf'=>'pdf_table','price_template'=>'price_template',default=>'ai'},'start'=>self::date($text('start'),false),'end'=>self::date($text('end'),true),'state'=>'draft',
             'error'=>$restricted?'ตรวจว่าราคานี้ใช้ขายสินค้าที่เลือกได้โดยไม่มีเงื่อนไขเพิ่มเติม':($product?'':(count($ids)>1?'พบหลายรุ่น':'กรุณาเลือกสินค้า'))];
    }
    private static function revisions(int $id,array $base):array {
        return array_map(fn($field)=>Writer::revision($id,$field),array_combine(array_keys($base),array_keys($base)));
    }
    private static function timestamp(string $time):int {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$time,wp_timezone());
        return $d&&$d->format('Y-m-d\TH:i')===$time?$d->getTimestamp():0;
    }
    private static function check(array $job,int $i):string {
        $r=$job['rows'][$i];$id=$r['product']['id']??0;$price=$r['price'];
        if (!$id) return 'เลือกสินค้าให้ตรงกับเอกสาร';
        if ($r['product']['blocked']) return 'มีโปรชั่วคราวที่ยังไม่ปิด พักรายการนี้ไว้';
        $remove=$job['mode']==='permanent'&&!empty($r['remove_sale']);
        if ((!$remove&&(!Policy::integer($price)||$price==='0'))||($remove&&$price!=='')) return 'ระบุราคาจำนวนเต็มมากกว่า 0 บาท';
        foreach($job['rows'] as $n=>$other) if ($n!==$i&&($other['product']['id']??0)===$id&&$other['state']!=='skip'&&!self::sameTarget($r,$other)) return 'สินค้าซ้ำแต่ราคาต่างกัน กรุณาตรวจสอบแถวที่ซ้ำก่อน';
        $mode=$job['mode'];$base=$r['product']['base'];$field=$mode==='regular'?'regular_price':'sale_price';
        if ($mode==='temporary') {
            $start=self::timestamp($r['start']);$end=self::timestamp($r['end']);
            if (!$start||!$end||$end<=max(time(),$start)) return 'ระบุวันเวลาให้ถูกต้องและยังไม่สิ้นสุด';
        } elseif (empty($r['scheduled_review'])&&$base[$field]===$price&&($mode==='regular'||$base['sale_dates']==='|')&&(!array_key_exists('linked_sale',$r)||$r['linked_sale']===$base['sale_price'])) return 'ราคาไม่เปลี่ยน กรุณาข้าม';
        $p=Writer::fresh($id);
        if ($mode==='regular'&&array_key_exists('linked_sale',$r)) {
            if (!Policy::integer($r['linked_sale'],true)||$r['linked_sale']==='0') return 'กรุณาระบุราคาโปรถาวรที่ถูกต้อง';
            if ($base['sale_dates']!=='|') return 'พบราคาโปรที่มีวันเวลา กรุณาตรวจสอบก่อน';
            $p=clone $p;$p->set_sale_price($r['linked_sale']);
        }
        $valid=Policy::validate($p,$field,$price,['price_change','expired_schedule'],!empty($r['product']['bundle']));
        if (is_wp_error($valid)&&$valid->get_error_code()==='price_relation'&&!empty($r['scheduled_review'])) return '';
        return is_wp_error($valid)?$valid->get_error_message():'';
    }
    private static function sameTarget(array $a,array $b):bool {
        return $a['price']===$b['price']&&($a['remove_sale']??false)===($b['remove_sale']??false)&&($a['linked_sale']??null)===($b['linked_sale']??null)&&$a['start']===$b['start']&&$a['end']===$b['end'];
    }
    public static function edit(array &$job,int $i,array $in):void {
        $r=&$job['rows'][$i];
        if (!in_array($r['state'],['reviewed','draft','skip'],true)) throw new \RuntimeException('รายการนี้แก้ไขไม่ได้');
        $override=self::needsConfirmation($r);
        if (($in['skip']??false)===true&&($in['skip_reason']??'')==='missing_product') {
            if (!empty($r['product']['id'])) throw new \RuntimeException('แถวนี้จับคู่สินค้าแล้ว กรุณาตรวจสอบอีกครั้ง');
            $r['state']='skip';$r['skip_reason']='missing_product';$r['error']='';
            return;
        }
        $id=(int)($in['product']??0);
        $old=$r['product'];
        $selected=self::product($id);
        $singleReview=($in['confirm_match']??false)===true&&($in['review']??false)===true;
        if (!empty($selected['bundle'])&&!empty($in['review'])&&!$singleReview) {
            throw new \RuntimeException('กรุณายืนยันราคาฐานของสินค้าชุดก่อนตรวจรายการ');
        }
        if ($singleReview) {
            $expected=$in['expected_product']??null;
            // Candidate labels are display-only and are excluded from the price snapshot.
            if (is_array($expected)) unset($expected['variation']);
            if (!$selected||$expected!==$selected) {
                throw new \RuntimeException('ข้อมูลสินค้าเปลี่ยนแล้ว กรุณาเปิดงานล่าสุดเพื่อตรวจราคาอีกครั้ง');
            }
        }
        if ($override&&($in['skip']??false)===true) {
            $r['state']='skip';$r['skip_reason']='excluded_by_user';$r['error']='';
            return;
        }
        if ($override) {
            if (($in['overrideKind']??false)!==true || !$selected) {
                throw new \RuntimeException('ตรวจเงื่อนไขในเอกสารและยืนยันว่าเป็นราคาขายตรงของสินค้าที่เลือกก่อน');
            }
            $r['originalKind']=$r['kind'];
            $r['kind']='fixed';
            $r['warning'].=' · ผู้ตรวจยืนยันว่าเป็นราคาขายตรงของสินค้าที่เลือก';
        }
        $r['product']=$selected;
        if ($r['product']&&$r['sku']!==''&&$r['sku']!==$r['product']['sku']&&(($old['id']??0)!==$id||$singleReview)) {
            $reason=Policy::changeReason($in['remap_reason']??'');
            if (is_wp_error($reason)||$reason==='') throw new \RuntimeException('กรุณาระบุเหตุผลที่เลือก SKU ต่างจากเอกสาร');
            $r['remap_reason']=$reason;
        }
        if (($old['id']??0)!==$id) {
            if (!$r['product']||$r['sku']===$r['product']['sku']) unset($r['remap_reason']);
            $r['method']='เลือกเอง';
            unset($r['base'],$r['revisions'],$r['reviewer'],$r['reviewedAt']);
        }
        $r['price']=self::price(substr((string)($in['price']??''),0,32));
        $r['remove_sale']=$job['mode']==='permanent'&&($in['remove_sale']??false)===true;
        $r['scheduled_review']=$job['mode']!=='temporary'&&($in['scheduled_review']??false)===true;
        if ($r['remove_sale']) $r['price']='';
        unset($r['linked_sale']);
        if ($job['mode']==='regular'&&($in['linked_sale_enabled']??false)===true) {
            if (!is_string($in['linked_sale']??null)) throw new \RuntimeException('ระบุราคาโปรถาวรที่จะเปลี่ยนพร้อมกัน');
            $r['linked_sale']=self::price($in['linked_sale']);
        }
        $r['start']=self::date((string)($in['start']??''),false);
        $r['end']=self::date((string)($in['end']??''),true);
        $r['state']=!empty($in['skip'])?'skip':'draft';
        $r['error']='';
        unset($r['skip_reason']);
        if ($r['state']==='skip') {$r['skip_reason']='excluded_by_user';return;}
        $r['error']=self::check($job,$i);
        if ($r['error']==='ราคาไม่เปลี่ยน กรุณาข้าม') { $r['state']='skip';$r['skip_reason']='no_change';return; }
        if (($override&&!$singleReview)||empty($in['review'])||$r['error']) return;
        if (!$singleReview&&$old!==$r['product']) {$r['error']='ข้อมูลสินค้าเปลี่ยนแล้ว กรุณาตรวจอีกครั้ง';return;}
        // Reduce native WooCommerce changes before binding review to field revisions.
        // Otherwise a recent legitimate product edit would be discovered only by Writer at commit.
        if (!ExternalChanges::drain([$id])||self::product($id)!==$r['product']) {$r['error']='กำลังตรวจข้อมูลราคาล่าสุด กรุณาตรวจอีกครั้ง';return;}
        global $wpdb;
        $pending=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.Schema::table('external_observations').' WHERE product_id=%d AND event_id IS NULL LIMIT 1',$id));
        if ($wpdb->last_error||$pending) {$r['error']='กำลังตรวจการเปลี่ยนราคาภายนอก กรุณาลองอีกครั้ง';return;}
        $r['state']='reviewed';$r['base']=$selected['base'];$r['revisions']=self::revisions($id,$r['base']);
        $r['reviewedAt']=time();$r['reviewer']=get_current_user_id();
        $r['duplicates']=[];
        foreach ($job['rows'] as $number=>&$other) {
            if ($number===$i||($other['product']['id']??0)!==$id||!in_array($other['state'],['draft','reviewed'],true)||!self::sameTarget($r,$other)) continue;
            $r['duplicates'][]=array_intersect_key($other,array_flip(['page','line','col','sku','origin']));
            $other['state']='skip';$other['skip_reason']='duplicate';$other['error']='รวมรายการซ้ำกับแถว '.($i+1);
        }
        unset($other);
    }
    private static function write(array $job,array $r,bool $undo):array|\WP_Error {
        global $wpdb;
        $id=$r['product']['id'];$mode=$job['mode'];$op=$undo?$r['undo']:$r['op'];
        $origin=match($r['origin']??'ai'){'pdf_table'=>'PDF Table','price_template'=>'Price Template',default=>'AI'};
        $reason=($undo?'ย้อนกลับ ':'').$origin.' #'.$job['id'].' หน้า '.($r['page']+1).' · อ่านได้ '.mb_substr($r['ai'],0,30).' · อนุมัติ '.$r['price'];
        if ($mode==='temporary') {
            if ($undo) {
                $state=$wpdb->get_var($wpdb->prepare('SELECT status FROM '.Schema::table('temporary_sales').' WHERE id=%s',$r['op']));
                if (!in_array($state,['pending','active'],true)) return API::error('state','โปรนี้ไม่ได้รอเริ่มหรือกำลังใช้งาน ตรวจสอบประวัติโปร',409);
                return TemporarySales::cancel($id,$r['op'],['confirmed'=>true,'expected_status'=>$state]);
            }
            return TemporarySales::create($id,['operation_id'=>$op,'price'=>$r['price'],'start'=>$r['start'],'end'=>$r['end'],'baseline'=>$r['base'],'confirmed'=>true,'large_change'=>true,'reason'=>$reason]);
        }
        $base=$undo?$r['after']:$r['base'];$rev=$undo?$r['afterRev']:$r['revisions'];
        $guard=static fn()=>TemporarySales::openPlan($id)?API::error('conflict','พบโปรชั่วคราว',409):true;
        if ($mode==='permanent') return Writer::salePlan($id,['operation_id'=>$op,
            'price'=>$undo?$r['base']['sale_price']:$r['price'],'dates'=>$undo?$r['base']['sale_dates']:'|',
            'baseline'=>$base,'base_revisions'=>$rev,'confirmed'=>true,'large_change'=>true,'zero_ack'=>$undo,'reason'=>$reason],$guard);
        $value=$undo?$r['base']['regular_price']:$r['price'];
        return Writer::transition($id,['operation_id'=>$op,'field'=>'regular_price','value'=>$value,'base_value'=>$base['regular_price'],
            'base_revision'=>$rev['regular_price'],'acknowledgements'=>['price_change','expired_schedule','zero_price'],'reason'=>$reason],
            ['expected'=>$base,'revisions'=>$rev,'target'=>['regular_price'=>$value,'sale_dates'=>$base['sale_dates']],
             'promotion'=>'ai_price','source'=>'ai_price','kind'=>'ai_price','guard'=>$guard,'record'=>static function(){}]);
    }
    public static function apply(array &$job,int $i,bool $undo,callable $checkpoint):void {
        $r=&$job['rows'][$i];$id=$r['product']['id']??0;
        if (!TemporarySales::canImport()||!Policy::accessible($id,true)||($undo&&!current_user_can('sdd_rollback'))) throw new \RuntimeException('ไม่มีสิทธิ์');
        if (!$undo&&(array_key_exists('linked_sale',$r)||!empty($r['scheduled_review']))) throw new \RuntimeException('กรุณายืนยันการปรับราคาจากหน้าตรวจสอบสรุป');
        $active=$undo?'undoing':'writing';
        if ($r['state']!==$active) {
            if ($r['state']!==($undo?'saved':'reviewed')) throw new \RuntimeException('สถานะไม่ตรง กรุณาโหลดงานอีกครั้ง');
            if (!$undo) {
                $now=self::product($id);
                if ($now!==$r['product']||self::revisions($id,$r['base'])!==$r['revisions']||self::check($job,$i)!=='') {
                    $r['state']='draft';$r['product']=$now;$r['error']='ข้อมูลเปลี่ยนหรือโปรหมดอายุ กรุณาตรวจอีกครั้ง';return;
                }
            }
            $r[$undo?'undo':'op']=wp_generate_uuid4();
            $r['state']=$active;
            $checkpoint();
        }
        $result=self::write($job,$r,$undo);
        if (is_wp_error($result)) {
            $r['error']=$result->get_error_message();
            if ($result->get_error_code()!=='operation_unknown') $r['state']=$undo?'saved':'draft';
            return;
        }
        $r['state']=$undo?'reverted':'saved';$r['error']='';
        if ($job['mode']==='temporary') {
            $r['promotion']=$result['promotion']['status']??'';
            if ($r['promotion']==='needs_review') {$r['state']='attention';$r['error']='ตรวจสอบโปรในหน้าสินค้า';}
        } elseif (!$undo) {
            $r['after']=array_intersect_key($result['values'],$r['base']);
            $r['afterRev']=array_intersect_key($result['revisions'],$r['base']);
        }
    }
}
