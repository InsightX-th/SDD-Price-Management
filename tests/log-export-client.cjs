const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'../assets/app.js'),'utf8');
const download=source.slice(source.indexOf('function downloadLogCsv('),source.indexOf('function LogViewer('));
test('log CSV retains original columns and exports only the approved diagnostic fields',async()=>{
 let blob,downloaded;
 const context=vm.createContext({Blob,URL:{createObjectURL:value=>{blob=value;return 'blob:fixture';},revokeObjectURL:()=>{}},setTimeout:fn=>fn(),document:{createElement:()=>({click(){downloaded=this.download;},remove(){}}),body:{appendChild(){}}}});
 vm.runInContext(download+';globalThis.download=downloadLogCsv;',context);
 context.download({id:'fixture',items:[{occurred_at:'2026-12-03T01:00:00Z',level:'ERROR',event:'publication_failure',request_id:'id',stage:'lock',database_error:'lock_wait',sql:'secret'},{occurred_at:'2026-12-02T09:00:00Z',level:'ERROR',event:'publication_failure',request_id:'old'}]});
 const csv=await blob.text();
 assert.match(csv,/"เวลา \(UTC\)","ระดับ","เหตุการณ์","Request ID","ขั้นตอน","สาเหตุฐานข้อมูล"/);
 assert.match(csv,/"lock","lock_wait"/);assert.match(csv,/"old","",""/);assert.doesNotMatch(csv,/secret|"sql"/);assert.equal(downloaded,'fixture.csv');
});
