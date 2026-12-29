<?php
/** Offline parser regression tests; no WordPress or provider access. */
declare(strict_types=1);
if (defined('ABSPATH') || PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/ai-documents.php';
use SDD\AIDocuments;

function check(bool $condition,string $scenario):void {
    if (!$condition) throw new RuntimeException($scenario);
    echo "PASS $scenario\n";
}
function rejects(string $file,string $name,string $scenario):void {
    try { iterator_to_array(AIDocuments::pages($file,$name)); }
    catch (RuntimeException $e) { check(true,$scenario); return; }
    throw new RuntimeException($scenario.' was accepted');
}
function workbook(string $file,string $cell,string $extra='',bool $formattedSku=false):void {
    $zip=new ZipArchive();
    if ($zip->open($file,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Test workbook');
    $zip->addFromString('xl/workbook.xml','<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Price" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/>'.$extra.'</Relationships>');
    $sku=$formattedSku?'<c r="A2" s="1"><v>42</v></c>':'<c r="A2" t="inlineStr"><is><t>00042</t></is></c>';
    if ($formattedSku) $zip->addFromString('xl/styles.xml','<styleSheet><numFmts><numFmt numFmtId="164" formatCode="00000"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="164"/></cellXfs></styleSheet>');
    $zip->addFromString('xl/worksheets/sheet1.xml','<worksheet><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>SKU</t></is></c><c r="B1" t="inlineStr"><is><t>new_price</t></is></c></row><row r="2">'.$sku.$cell.'</row></sheetData></worksheet>');
    $zip->close();
}
$file=tempnam(sys_get_temp_dir(),'sdd-parser-');
try {
    file_put_contents($file,"\xEF\xBB\xBF\"SKU\",\"new_price\",name\n00042,1000.00,Product\n");
    $page=iterator_to_array(AIDocuments::pages($file,'prices.csv'))[0];
    check($page['cells'][2][0]==='00042','CSV BOM, quoted header and leading zero SKU');
    $rows=AIDocuments::templateRows($page,'regular');
    check(count($rows)===1&&$rows[0]['sku']==='00042'&&$rows[0]['price']==='1000.00'&&$rows[0]['column']===2,'source values and coordinates preserved');
    check(AIDocuments::templateRows($page,'temporary')===null,'template does not alter temporary promotion workflow');
    $page['header'][]='new_price';
    check(AIDocuments::templateRows($page,'regular')===null,'ambiguous header requires mapping');
    rejects($file,'prices.xlsx','CSV cannot masquerade as XLSX');
    workbook($file,'<c r="B2"><v>1200</v></c>');
    $page=iterator_to_array(AIDocuments::pages($file,'prices.xlsx'))[0];
    check(AIDocuments::templateRows($page,'permanent')[0]['sku']==='00042','XLSX text SKU preserved');
    workbook($file,'<c r="B2"><v>1200</v></c>','',true);
    $page=iterator_to_array(AIDocuments::pages($file,'prices.xlsx'))[0];
    check(AIDocuments::templateRows($page,'regular')[0]['sku']==='00042','XLSX zero-padded numeric SKU preserved from cell format');
    workbook($file,'<c r="B2"><f>600+600</f><v>1200</v></c>');
    rejects($file,'prices.xlsx','cached formula value rejected');
    workbook($file,'<c r="B2"><v>1200</v></c>','<Relationship Id="rId2" TargetMode="External" Target="https://example.invalid/book.xlsx"/>');
    rejects($file,'prices.xlsx','external relationship rejected');
    rejects($file,'prices.csv','XLSX cannot masquerade as CSV');
    workbook($file,'<c r="B2"><v>1200</v></c>');
    $zip=new ZipArchive();$zip->open($file);
    $zip->addFromString('xl/workbook.xml','<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="First" r:id="rId1"/><sheet name="Second" r:id="rId2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Target="worksheets/sheet2.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet2.xml','<worksheet><sheetData><row r="4"><c r="A4" t="inlineStr"><is><t>new_price</t></is></c><c r="B4" t="inlineStr"><is><t>SKU</t></is></c></row><row r="5"><c r="A5"><v>2400</v></c><c r="B5" t="inlineStr"><is><t>00043</t></is></c></row></sheetData></worksheet>');
    $zip->close();
    $sheets=iterator_to_array(AIDocuments::pages($file,'prices.xlsx'));
    check(count($sheets)===2&&$sheets[0]['sheet']==='First'&&$sheets[1]['sheet']==='Second'&&AIDocuments::templateRows($sheets[0],'regular')[0]['sku']==='00042'&&AIDocuments::templateRows($sheets[1],'regular')[0]['sku']==='00043'&&AIDocuments::templateRows($sheets[1],'regular')[0]['column']===1,'multi-sheet Excel mapping uses each sheet header and exact SKU');
    check(AIDocuments::mappedRows($sheets[1],2,1)[0]['row']===5,'manual mapping preserves original sheet row');
    $zip=new ZipArchive();$zip->open($file);$zip->addFromString('xl/vbaProject.bin','synthetic macro');$zip->close();
    rejects($file,'prices.xlsx','macro payload rejected');
    workbook($file,'<c r="B2"><v>1200</v></c>');
    $zip=new ZipArchive();$zip->open($file);$zip->addFromString('xl/embeddings/object.bin','synthetic embedded payload');$zip->close();
    rejects($file,'prices.xlsx','embedded active object rejected');
    workbook($file,'<c r="B2"><v>1200</v></c>');
    $zip=new ZipArchive();$zip->open($file);$zip->addFromString('xl/oversized.xml',str_repeat('A',8000001));$zip->close();
    rejects($file,'prices.xlsx','compressed oversized entry rejected before decompression');
    workbook($file,'<c r="B2"><v>1200</v></c>');
    $zip=new ZipArchive();$zip->open($file);$zip->addFromString('../outside.txt','synthetic traversal payload');$zip->close();
    rejects($file,'prices.xlsx','archive path traversal rejected');
    workbook($file,'<c r="B2"><v>1200</v></c>');
    $zip=new ZipArchive();$zip->open($file);
    check($zip->setEncryptionName('xl/worksheets/sheet1.xml',ZipArchive::EM_AES_256,'fixture-only'),'encrypted workbook fixture created');
    $zip->close();
    rejects($file,'prices.xlsx','encrypted workbook rejected');
    file_put_contents($file,"SKU,new_price\n00042,".str_repeat('1',33000)."\n");
    rejects($file,'prices.csv','oversized CSV row rejected');
    file_put_contents($file,"PK\x03\x04corrupt");
    rejects($file,'prices.xlsx','corrupt workbook rejected');
} finally { unlink($file); }
