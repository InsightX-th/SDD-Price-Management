const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const {test}=require('node:test');
const source=fs.readFileSync(require('node:path').join(__dirname,'../assets/app.js'),'utf8');
const start=source.indexOf(' useEffect(()=>{\n  const g=++generation.current;let live=true;');
assert.ok(start>=0);
const effect=source.slice(start,source.indexOf('\n useEffect(',start+1));
const flush=()=>new Promise(resolve=>setImmediate(resolve));
function setup(){
 const pending=[];let cleanup,data={},loading,error='',session=false;
 const context=vm.createContext({AbortController,catalogKey:'search=mic&scope=all',scope:'all',tick:0,generation:{current:0},
  useEffect:fn=>{cleanup=fn();},setData:value=>{data=typeof value==='function'?value(data):value;},
  setLoading:value=>{loading=value;},setError:value=>{error=value;},setSession:value=>{session=value;},
  api:(path,body,retry,signal)=>new Promise((resolve,reject)=>pending.push({path,signal,resolve,reject}))});
 return {pending,run:()=>vm.runInContext(effect,context),cleanup:()=>cleanup(),state:()=>({data,loading,error,session}),context};
}
test('table becomes usable while counts are still pending; counts preserve later item updates',async()=>{
 const s=setup();s.run();assert.equal(s.pending.length,1);assert.match(s.pending[0].path,/include_counts=0$/);
 s.pending[0].resolve({items:[{id:'1'}],total:5});await flush();
 assert.equal(s.state().loading,false);assert.equal(s.state().data.items[0].id,'1');assert.equal(s.pending.length,2);assert.match(s.pending[1].path,/^product-counts\?/);
 s.state().data.items[0].price='120';s.pending[1].resolve({tab_counts:{all:5,recent:2}});await flush();
 assert.equal(s.state().data.items[0].price,'120');assert.equal(s.state().data.tab_counts.recent,2);assert.equal(s.state().data.counts_loading,false);
});
test('failed counts preserve a usable table and the active tab total',async()=>{
 const s=setup();s.run();s.pending[0].resolve({items:[{id:'1'}],total:5});await flush();
 s.pending[1].reject(new Error('timeout'));await flush();
 assert.equal(s.state().error,'');assert.equal(s.state().loading,false);assert.equal(s.state().data.tab_counts.all,5);assert.equal(s.state().data.counts_loading,false);
});
test('late counts from an old filter cannot replace new results',async()=>{
 const s=setup();s.run();s.pending[0].resolve({items:[{id:'old'}],total:5});await flush();s.cleanup();
 s.context.catalogKey='search=new&scope=all';s.run();s.pending[2].resolve({items:[{id:'new'}],total:1});await flush();
 s.pending[1].resolve({tab_counts:{all:999}});await flush();
 assert.equal(s.state().data.items[0].id,'new');assert.equal(s.state().data.tab_counts.all,1);
 s.pending[3].resolve({tab_counts:{all:1}});await flush();
});
test('unmounted or superseded list requests do not start counts',async()=>{
 const s=setup();s.run();s.cleanup();assert.equal(s.pending[0].signal.aborted,true);s.pending[0].resolve({items:[],total:0});await flush();assert.equal(s.pending.length,1);
});
