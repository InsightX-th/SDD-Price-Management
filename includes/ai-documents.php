<?php
declare(strict_types=1);
namespace SDD;

final class AIDocuments {
    private static function xml(\ZipArchive $zip,string $path):\SimpleXMLElement {
        $raw=$zip->getFromName($path);
        if (!$raw || preg_match('/<!DOCTYPE|<!ENTITY/i',$raw) || !($xml=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA))) throw new \RuntimeException('อ่าน XML ใน Excel ไม่สำเร็จ');
        return $xml;
    }
    private static function value(\SimpleXMLElement $cell):string {
        return implode('',array_map('strval',$cell->xpath('.//*[local-name()="t"]')?:[]));
    }
    private static function excel(string $file):\Generator {
        if (!class_exists('ZipArchive')||!function_exists('simplexml_load_string')) throw new \RuntimeException('ต้องเปิด PHP Zip และ SimpleXML');
        $zip=new \ZipArchive;
        if ($zip->open($file, \ZipArchive::CHECKCONS)!==true) throw new \RuntimeException('ไฟล์ Excel ไม่ถูกต้อง');
        try {
            if ($zip->numFiles>1500) throw new \RuntimeException('ไฟล์ Excel มีส่วนประกอบมากเกินไป');
            $size=0;
            for ($i=0;$i<$zip->numFiles;$i++) {
                $stat=$zip->statIndex($i);
                $size+=$stat['size'];
                $name=strtolower($stat['name']);
                if ($size>32000000||$stat['size']>8000000||!empty($stat['encryption_method']) ||
                    preg_match('~(?:^|/)(?:\.\.?)(?:/|$)|^/|\\\\|vbaproject|(?:^|/)(?:externallinks|embeddings|activex|macrosheets)/~',$name)) {
                    throw new \RuntimeException('Excel ใหญ่เกินไป เข้ารหัส หรือมีเนื้อหาที่ไม่รองรับ');
                }
                if (str_ends_with($name,'.rels')) {
                    foreach (self::xml($zip,$stat['name'])->Relationship as $rel) {
                        if (strcasecmp((string)$rel['TargetMode'],'External')===0) throw new \RuntimeException('Excel มีลิงก์ภายนอก กรุณาลบก่อนนำเข้า');
                    }
                }
            }
            $strings=[];
            if ($zip->locateName('xl/sharedStrings.xml')!==false) {
                foreach(self::xml($zip,'xl/sharedStrings.xml')->si as $s) $strings[]=self::value($s);
            }
            $padding=[];
            if ($zip->locateName('xl/styles.xml')!==false) {
                $styles=self::xml($zip,'xl/styles.xml');$formats=[];
                foreach($styles->numFmts->numFmt??[] as $format) {
                    $code=(string)$format['formatCode'];
                    if (preg_match('/^0{2,200}$/D',$code)) $formats[(int)$format['numFmtId']]=strlen($code);
                }
                foreach($styles->cellXfs->xf??[] as $index=>$style) $padding[]=$formats[(int)$style['numFmtId']]??0;
            }
            $targets=[];
            foreach(self::xml($zip,'xl/_rels/workbook.xml.rels')->Relationship as $rel) $targets[(string)$rel['Id']]=(string)$rel['Target'];
            foreach(self::xml($zip,'xl/workbook.xml')->sheets->sheet as $sheet) {
                $id=(string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $target=$targets[$id]??'';
                if (!preg_match('~^(?:/xl/)?worksheets/sheet\d+\.xml$~D',$target)) throw new \RuntimeException('ไม่รองรับ Sheet ชนิดนี้');
                $xml=self::xml($zip,str_starts_with($target,'/')?substr($target,1):'xl/'.$target);
                foreach($xml->sheetData->row as $r) {
                    $cells=[];
                    foreach($r->c as $c) {
                        if (isset($c->f)) throw new \RuntimeException('Excel มีสูตรคำนวณ กรุณาวางเป็นค่าแล้วนำเข้าใหม่');
                        preg_match('/^[A-Z]+/',(string)$c['r'],$m);
                        $n=0;
                        foreach(str_split($m[0]??'') as $ch) $n=$n*26+ord($ch)-64;
                        if (!$n||$n>100) throw new \RuntimeException('รองรับไม่เกิน 100 คอลัมน์');
                        while(count($cells)<$n) $cells[]='';
                        $cells[$n-1]=match((string)$c['t']){
                            's'=>$strings[(int)$c->v]??'', 'inlineStr'=>self::value($c),
                            default=>(string)$c->v
                        };
                        $width=$padding[(int)$c['s']]??0;
                        if ($width&&in_array((string)$c['t'],['','n'],true)&&preg_match('/^\d+$/D',$cells[$n-1])) $cells[$n-1]=str_pad($cells[$n-1],$width,'0',STR_PAD_LEFT);
                    }
                    yield [(string)$sheet['name'],(int)$r['r'],$cells];
                }
            }
        } finally { $zip->close(); }
    }
    private static function csv(string $file):\Generator {
        $fp=fopen($file,'rb'); $n=0;
        if (!$fp) throw new \RuntimeException('เปิดไฟล์ CSV ไม่สำเร็จ');
        try {
            // Remove the UTF-8 BOM before CSV quoting is interpreted.
            if (fread($fp,3)!=="\xEF\xBB\xBF") rewind($fp);
            while(!feof($fp)) {
                $offset=ftell($fp);
                $cells=fgetcsv($fp,0,',','"','');
                if ($cells===false) break;
                if (ftell($fp)-$offset>32000) throw new \RuntimeException('แถว CSV ยาวเกินไป');
                yield ['CSV',++$n,$cells];
            }
        } finally { fclose($fp); }
    }
    /** A price template has explicit source columns and needs no provider to interpret it. */
    public static function templateRows(array $page,string $mode):?array {
        if (!in_array($mode,['regular','permanent'],true)||!isset($page['header'],$page['cells'])) return null;
        $header=array_map(static fn($cell)=>strtolower(trim((string)$cell)),$page['header']);
        foreach (['sku','new_price'] as $required) {
            if (count(array_keys($header,$required,true))!==1) return null;
        }
        $sku=array_search('sku',$header,true);
        $price=array_search('new_price',$header,true);
        $name=array_search('name',$header,true);
        return self::mappedRows($page,$sku+1,$price+1,$name===false?0:$name+1);
    }
    public static function mappedRows(array $page,int $sku,int $price,int $name=0):array {
        if (!isset($page['cells'])||$sku<1||$price<1||$sku>100||$price>100||$name<0||$name>100||$sku===$price||($name&&in_array($name,[$sku,$price],true))) throw new \RuntimeException('กรุณาเลือกคอลัมน์ SKU และราคาใหม่ให้ถูกต้อง');
        $rows=[];
        foreach ($page['cells'] as $number=>$cells) {
            if ($number===($page['header_row']??null)) continue;
            $rows[]=['sku'=>trim((string)($cells[$sku-1]??'')),
                'model'=>$name?trim((string)($cells[$name-1]??'')):'',
                'price'=>(string)($cells[$price-1]??''),'row'=>(int)$number,'column'=>$price,'kind'=>'fixed'];
        }
        return $rows;
    }
    /**
     * Strict selectable-PDF retail table. A page with an ambiguous price header,
     * an unrecognized product row or an inconsistent effective date goes through AI.
     * The price-list effective date is informational; regular price writes still
     * require the existing manual review and confirmation.
     */
    public static function retailPdfRows(string $text,string $mode):?array {
        if ($mode!=='regular') return null;
        $lines=explode("\n",str_replace("\r\n","\n",$text));
        $head=array_slice($lines,0,14,true);
        $date=null;$columns=null;$retail=false;
        foreach ($head as $i=>$raw) {
            $line=trim($raw);
            if (preg_match('/^RATES VALID FROM (\d{2}-[A-Z]+-\d{4})\s{2,}RATE INCL\. VAT$/iD',$line,$matches)) {
                $date=\DateTimeImmutable::createFromFormat('!d-F-Y',$matches[1]);
                if (!$date||strtoupper($date->format('d-F-Y'))!==strtoupper($matches[1])) return null;
            }
            if (strcasecmp($line,'RETAIL')===0) $retail=true;
            if (preg_match('/^SKU\s{2,}PRODUCT NAME\s{2,}UOM$/iD',$line)) $columns=$i;
        }
        if (!$date||$columns===null||!$retail) return null;
        // Strict layout: the date under the single Retail column must match the effective-date heading.
        $short=strtoupper($date->format('d M Y'));
        if (strtoupper(trim($lines[$columns+1]??''))!==$short) return null;
        $rows=[];$seen=[];$footer=false;$pageFooter=false;
        $skuPattern='/^(?:[0-9]{4,}|[A-Z0-9]{3,}-[A-Z0-9]{3,})$/D';
        foreach (array_slice($lines,$columns+2,null,true) as $i=>$raw) {
            $line=trim($raw);
            if ($line==='') continue;
            if (strcasecmp($line,'Valid as of '.$date->format('d-M-Y'))===0) {$footer=true;continue;}
            if (preg_match('/^Page [1-9]\d* of [1-9]\d*$/iD',$line)) {$pageFooter=true;continue;}
            // A row following the document footer is unexpected.
            if ($footer||$pageFooter) return null;
            $cells=preg_split('/\s{2,}/u',$line);
            if (count($cells)===1) {
                // Category headings are permitted, not product rows lacking a price or other cell.
                $first=explode(' ',$line,2)[0];
                if (!preg_match('/^[A-Z0-9][A-Z0-9 &\/+().,\-]+$/D',$line)
                    ||preg_match($skuPattern,$first)||preg_match('/(?:^|\s)[\d,]{3,}$/D',$line)
                    ||preg_match('/\b(?:PROMO(?:TION)?|FREE|GIFT|DISCOUNT|SPECIAL|CLEARANCE|OFFER|DEALER|NET|CONDITIONS?|BUNDLE)\b/i',$line)) return null;
                continue;
            }
            if (count($cells)!==4) return null;
            [$sku,$model,$uom,$price]=$cells;
            if (!preg_match($skuPattern,$sku)||isset($seen[$sku])||$model===''
                ||!preg_match('/^(?:EA|PR|SET|KIT|PK|PAIR|[1-9]\d*-PACK)$/D',$uom)
                ||!preg_match('/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.0{1,2})?$/D',$price)) return null;
            $price=ltrim(str_replace(',','',explode('.',$price)[0]),'0');
            if ($price===''||strlen($price)>12) return null;
            $seen[$sku]=true;
            $warning='ราคา Retail รวม VAT · มีผล '.$date->format('d/m/Y').' · หน่วย '.$uom.' · ตรวจวันที่และหน่วยขายก่อนยืนยัน';
            $rows[]=['sku'=>$sku,'model'=>$model,'price'=>$price,'regular'=>$price,'kind'=>'fixed','row'=>$i+1,'warning'=>$warning];
        }
        return $rows&&$footer&&$pageFooter?$rows:null;
    }
    /**
     * Dense text pages use bounded, disjoint extraction ranges. Original line
     * numbers remain stable for review; nearby and document context are read-only.
     */
    public static function ocrSegments(string $text):array {
        $lines=explode("\n",str_replace("\r\n","\n",$text));
        $numbered=[];
        foreach ($lines as $index=>$line) if (trim($line)!=='') $numbered[$index+1]=trim($line);
        if (count($numbered)<=14&&strlen($text)<=2400) return [];
        $groups=[];$group=[];$bytes=0;
        foreach ($numbered as $line=>$value) {
            if ($group&&(count($group)>=10||$bytes+strlen($value)>1600)) {
                $groups[]=$group;$group=[];$bytes=0;
            }
            $group[$line]=$value;$bytes+=strlen($value);
        }
        if ($group) $groups[]=$group;
        if (count($groups)<2) return [];
        $segments=[];$format=static function(array $rows):string {
            $out=[];
            foreach ($rows as $line=>$value) $out[]=$line.' | '.$value;
            return implode("\n",$out);
        };
        $keys=array_keys($numbered);
        $reference=array_slice($numbered,0,4,true)+array_slice($numbered,-4,null,true);
        foreach ($groups as $target) {
            $start=array_key_first($target);$end=array_key_last($target);
            $first=array_search($start,$keys,true);$last=array_search($end,$keys,true);
            $context=$reference;
            if ($first>0) $context[$keys[$first-1]]=$numbered[$keys[$first-1]];
            if (isset($keys[$last+1])) $context[$keys[$last+1]]=$numbered[$keys[$last+1]];
            $context=array_diff_key($context,$target);ksort($context);
            // Bound repeated context without truncating any target line.
            $context=array_map(static fn($line)=>mb_strcut($line,0,240,'UTF-8'),$context);
            $input="Read ONLY the TARGET lines {$start}-{$end}. Preserve original line numbers for row. Reference lines are context for titles, dates, headers, terms and adjacent line continuation only; do not extract items solely from reference lines.\nREFERENCE (context only):\n".$format($context)."\nTARGET (extract items only here):\n".$format($target);
            $segments[]=['start'=>$start,'end'=>$end,'input'=>$input];
        }
        return $segments;
    }
    public static function pages(string $file,string $name):\Generator {
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if (in_array($ext,['jpg','jpeg','png','webp'],true)) {
            $meta=@getimagesize($file);
            if (!$meta||!in_array($meta['mime'],['image/jpeg','image/png','image/webp'],true)||$meta[0]*$meta[1]>40000000) throw new \RuntimeException('ภาพไม่ถูกต้องหรือขนาดเกิน 40 ล้านพิกเซล');
            $editor=wp_get_image_editor($file);
            if (is_wp_error($editor)) throw new \RuntimeException('เซิร์ฟเวอร์เปิดภาพนี้ไม่ได้');
            if (max($meta[0],$meta[1])>2400) $editor->resize(2400,2400,false);
            $tmp=wp_tempnam('sdd-source.jpg');
            if (!$tmp) throw new \RuntimeException('สร้างไฟล์ภาพชั่วคราวไม่ได้');
            try {
                $out=$editor->save($tmp.'.jpg','image/jpeg');
                if (is_wp_error($out)) throw new \RuntimeException('แปลงภาพเป็น JPEG ไม่สำเร็จ');
                $bytes=file_get_contents($out['path']);
            } finally {
                wp_delete_file($tmp);
                wp_delete_file($tmp.'.jpg');
            }
            if (!$bytes||strlen($bytes)>6000000) throw new \RuntimeException('แปลงรูปภาพไม่สำเร็จ');
            yield ['image'=>'data:image/jpeg;base64,'.base64_encode($bytes)];
            return;
        }
        if (!in_array($ext,['xlsx','csv'],true)) throw new \RuntimeException('ชนิดไฟล์ไม่รองรับ');
        if (!is_file($file)||filesize($file)>20*1024*1024) throw new \RuntimeException('ไฟล์ราคาใหญ่เกินไปหรือไม่สามารถอ่านได้');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file);
        if ($ext==='xlsx'&&!in_array($mime,['application/zip','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],true) ||
            $ext==='csv'&&!in_array($mime,['text/plain','text/csv'],true)) throw new \RuntimeException('ชนิดข้อมูลในไฟล์ไม่ตรงกับนามสกุล');
        $rows=[];$size=0;$prev='';
        foreach(($ext==='xlsx'?self::excel($file):self::csv($file)) as [$sheet,$number,$cells]) {
            if (!trim(implode('',$cells))) continue;
            $line=implode('',$cells);
            if (count($cells)>100||strlen($line)>8000||!mb_check_encoding($line,'UTF-8')||str_contains($line,"\0")) throw new \RuntimeException('ตรวจสอบขนาดแถวและการเข้ารหัส UTF-8');
            if ($rows && ($prev!==$sheet||count($rows)>=25||$size+strlen($line)>24000)) {
                yield ['sheet'=>$prev,'header'=>$header,'header_row'=>$headerRow,'cells'=>$rows];$rows=[];$size=0;
            }
            if ($prev!==$sheet) { $header=$cells; $headerRow=$number; }
            $prev=$sheet;$size+=strlen($line);$rows[$number]=$cells;
        }
        if ($rows) yield ['sheet'=>$prev,'header'=>$header,'header_row'=>$headerRow,'cells'=>$rows];
    }
}
