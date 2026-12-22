<?php
declare(strict_types=1);
namespace SDD;

final class AIPrices {
    private static function product(int $id):array {
        if (!$id||!Policy::accessible($id,true)||!($p=Writer::fresh($id))||!$p->is_type(['simple','variation'])) return [];
        return ['id'=>$id,'name'=>$p->get_name(),'sku'=>$p->get_sku(),'current'=>$p->get_price(),
            'base'=>TemporarySales::snapshot($p),'blocked'=>TemporarySales::openPlan($id)];
    }
    public static function search(string $q,int $page=1):array {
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
        $limit=40;
        $offset=(max(1,min(10000,$page))-1)*$limit;
        $sql="SELECT p.ID FROM $wpdb->posts p
              LEFT JOIN $wpdb->posts parent ON parent.ID=p.post_parent AND p.post_type='product_variation'
              LEFT JOIN $lookup l ON l.product_id=p.ID LEFT JOIN $lookup pl ON pl.product_id=parent.ID
              WHERE p.post_type IN ('product','product_variation') AND p.post_status='publish'
              AND (p.ID=%d OR parent.ID=%d OR ($where))
              ORDER BY (p.ID=%d) DESC,(l.sku=%s) DESC,(p.post_title=%s) DESC,p.ID LIMIT %d OFFSET %d";
        $ids=$wpdb->get_col($wpdb->prepare($sql,array_merge($args,[$id,$q,$q,$limit+1,$offset])));
        if ($wpdb->last_error) throw new \RuntimeException('ค้นหาไม่สำเร็จ กรุณาลองอีกครั้ง');
        $items=[];
        foreach(array_slice($ids,0,$limit) as $candidate){
            $item=self::product((int)$candidate);
            if (!$item) continue;
            $product=wc_get_product((int)$candidate);
            $item['variation']=$product && $product->is_type('variation')?wp_strip_all_tags(wc_get_formatted_variation($product,true,true)):'';
            $items[]=$item;
        }
        return ['items'=>$items,'more'=>count($ids)>$limit];
    }
    private static function price(string $raw):string {
        $s=trim($raw);
        return preg_match('/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.0{1,2})?$/D',$s)?str_replace(',','',explode('.',$s)[0]):$s;
    }
    private static function date(string $v,bool $end):string {
        if (!preg_match('/^(\d{4})-(\d\d-\d\d)(?:[T ](\d\d:\d\d))?$/D',$v,$m)) return '';
        return ((int)$m[1]>2400?(int)$m[1]-543:$m[1]).'-'.$m[2].'T'.($m[3]??($end?'23:59':'00:00'));
    }
    public static function row(array $data,array $src,int $page):array {
        $text=fn($k)=>mb_substr(sanitize_text_field((string)($data[$k]??'')),0,200);
        $sku=$text('sku');$model=$text('model');$brand=$text('brand');
        $ids=$sku?Catalog::skuMatches($sku,true):[];
        $method='SKU';
        if (!$ids&&$model) {
            $ids=TemporarySales::modelMatches($model);
            $method='รุ่นใกล้เคียง ตรวจรหัสและรุ่นย่อย';
        }
        $product=count($ids)===1?self::product((int)$ids[0]):[];
        $ai=$text('price');$price=self::price($ai);
        $warning=$text('warning');$kind=$text('kind');
        $line=(int)($data['row']??0);$col=(int)($data['column']??0);
        if (isset($src['cells'])) {
            $cell=$src['cells'][$line][$col-1]??null;
            if ($cell===null) {$warning.=' ระบุเซลล์ราคาไม่ได้';$line=$col=0;}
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
        $regular=(float)self::price($text('regular'));$discount=$text('discount');
        if ($regular>0&&is_numeric($discount)&&abs($regular*(1-(float)$discount/100)-(float)$price)>1) $warning.=' ราคากับส่วนลดไม่ตรงกัน';
        $skip=in_array($kind,['gift','conditional','bundle'],true);
        if (!$skip&&$kind!=='fixed') $warning.=' ตรวจเงื่อนไขและช่องทางขาย';
        return compact('page','sku','model','brand','ai','price','product','kind','line','col','box','warning','method')+
            ['origin'=>($src['structured_method']??'')==='retail_pdf'?'pdf_table':'ai','start'=>self::date($text('start'),false),'end'=>self::date($text('end'),true),'state'=>$skip?'skip':'draft',
             'error'=>$skip?'ของแถม โปรแบบมีเงื่อนไข หรือราคาชุด':($product?'':(count($ids)>1?'พบหลายรุ่น':'กรุณาเลือกสินค้า'))];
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
        if (!Policy::integer($price)||$price==='0') return 'ระบุราคาจำนวนเต็มมากกว่า 0 บาท';
        foreach($job['rows'] as $n=>$other) if ($n!==$i&&($other['product']['id']??0)===$id&&$other['state']!=='skip') return 'สินค้าซ้ำ กรุณาข้ามแถวที่ซ้ำก่อน';
        $mode=$job['mode'];$base=$r['product']['base'];$field=$mode==='regular'?'regular_price':'sale_price';
        if ($mode==='temporary') {
            $start=self::timestamp($r['start']);$end=self::timestamp($r['end']);
            if (!$start||!$end||$end<=max(time(),$start)) return 'ระบุวันเวลาให้ถูกต้องและยังไม่สิ้นสุด';
        } elseif ($base[$field]===$price&&($mode==='regular'||$base['sale_dates']==='|')) return 'ราคาไม่เปลี่ยน กรุณาข้าม';
        $valid=Policy::validate(Writer::fresh($id),$field,$price,['price_change','expired_schedule']);
        return is_wp_error($valid)?$valid->get_error_message():'';
    }
    public static function edit(array &$job,int $i,array $in):void {
        $r=&$job['rows'][$i];
        if (!in_array($r['state'],['reviewed','draft','skip'],true)) throw new \RuntimeException('รายการนี้แก้ไขไม่ได้');
        $override=in_array($r['kind'],['gift','conditional','bundle'],true);
        if ($override) {
            if (($in['overrideKind']??false)!==true || !self::product((int)($in['product']??0))) {
                throw new \RuntimeException('ตรวจเงื่อนไขในเอกสารและยืนยันว่าเป็นราคาขายตรงของสินค้าที่เลือกก่อน');
            }
            $r['originalKind']=$r['kind'];
            $r['kind']='fixed';
            $r['warning'].=' · ผู้ตรวจยืนยันว่าเป็นราคาขายตรงของสินค้าที่เลือก';
        }
        $id=(int)($in['product']??0);
        $old=$r['product'];$r['product']=self::product($id);
        if (($old['id']??0)!==$id) {
            $r['method']='เลือกเอง';
            unset($r['base'],$r['revisions'],$r['reviewer'],$r['reviewedAt']);
        }
        $r['price']=self::price(substr((string)($in['price']??''),0,32));
        $r['start']=self::date((string)($in['start']??''),false);
        $r['end']=self::date((string)($in['end']??''),true);
        $r['state']=!empty($in['skip'])?'skip':'draft';
        $r['error']='';
        if ($r['state']==='skip') return;
        $r['error']=self::check($job,$i);
        if ($override||empty($in['review'])||$r['error']) return;
        if ($old!==$r['product']) {$r['error']='ข้อมูลสินค้าเปลี่ยนแล้ว กรุณาตรวจอีกครั้ง';return;}
        $r['state']='reviewed';$r['base']=$old['base'];$r['revisions']=self::revisions($id,$r['base']);
        $r['reviewedAt']=time();$r['reviewer']=get_current_user_id();
    }
    private static function write(array $job,array $r,bool $undo):array|\WP_Error {
        global $wpdb;
        $id=$r['product']['id'];$mode=$job['mode'];$op=$undo?$r['undo']:$r['op'];
        $origin=($r['origin']??'ai')==='pdf_table'?'PDF Table':'AI';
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
