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
        if ($zip->open($file)!==true||$zip->numFiles>1500) throw new \RuntimeException('ไฟล์ Excel ไม่ถูกต้อง');
        $size=0;
        for ($i=0;$i<$zip->numFiles;$i++) {
            $stat=$zip->statIndex($i);
            $size+=$stat['size'];
            if ($size>32000000||$stat['size']>8000000||str_contains(strtolower($stat['name']),'vbaproject')) throw new \RuntimeException('Excel ใหญ่เกินไปหรือมี Macro');
        }
        $strings=[];
        if ($zip->locateName('xl/sharedStrings.xml')!==false) {
            foreach(self::xml($zip,'xl/sharedStrings.xml')->si as $s) $strings[]=self::value($s);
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
                    preg_match('/^[A-Z]+/',(string)$c['r'],$m);
                    $n=0;
                    foreach(str_split($m[0]??'') as $ch) $n=$n*26+ord($ch)-64;
                    if (!$n||$n>100) throw new \RuntimeException('รองรับไม่เกิน 100 คอลัมน์');
                    while(count($cells)<$n) $cells[]='';
                    $cells[$n-1]=match((string)$c['t']){
                        's'=>$strings[(int)$c->v]??'', 'inlineStr'=>self::value($c),
                        default=>isset($c->f)&&!isset($c->v)?'[สูตรไม่มีผลลัพธ์]':(string)$c->v
                    };
                }
                yield [(string)$sheet['name'],(int)$r['r'],$cells];
            }
        }
        $zip->close();
    }
    private static function csv(string $file):\Generator {
        $fp=fopen($file,'rb'); $n=0;
        while(($cells=fgetcsv($fp,0,',','"',''))!==false) {
            if (!$n) $cells[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$cells[0]);
            yield ['CSV',++$n,$cells];
        }
        fclose($fp);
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
        $rows=[];$size=0;$prev='';
        foreach(($ext==='xlsx'?self::excel($file):self::csv($file)) as [$sheet,$number,$cells]) {
            if (!trim(implode('',$cells))) continue;
            $line=implode('',$cells);
            if (count($cells)>100||strlen($line)>8000||!mb_check_encoding($line,'UTF-8')||str_contains($line,"\0")) throw new \RuntimeException('ตรวจสอบขนาดแถวและการเข้ารหัส UTF-8');
            if ($rows && ($prev!==$sheet||count($rows)>=25||$size+strlen($line)>24000)) {
                yield ['sheet'=>$prev,'header'=>$header,'cells'=>$rows];$rows=[];$size=0;
            }
            if ($prev!==$sheet) $header=$cells;
            $prev=$sheet;$size+=strlen($line);$rows[$number]=$cells;
        }
        if ($rows) yield ['sheet'=>$prev,'header'=>$header,'cells'=>$rows];
    }
}
