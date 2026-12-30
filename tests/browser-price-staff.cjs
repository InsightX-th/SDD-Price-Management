/* Actual Staff workflow and unauthorized REST mutations on a disposable loopback site. */
const test=require('node:test');
const assert=require('node:assert/strict');
const base=new URL(process.env.SDD_STAFF_TEST_URL||'http://127.0.0.1:18766');
if(!['127.0.0.1','localhost','[::1]'].includes(base.hostname))throw Error('Browser fixture must use loopback');
const configured=!!(process.env.SDD_STAFF_TEST_USER&&process.env.SDD_STAFF_TEST_PASSWORD&&process.env.SDD_STAFF_TEST_SKU);
test('Staff prepares/submits price intent but has no financial mutation permission',{skip:!configured},async()=>{
    const {chromium}=require('playwright');const browser=await chromium.launch({headless:true});const page=await browser.newPage({viewport:{width:1366,height:900}});
    const workspace=base.origin+'/wp-admin/admin.php?page=sdd-stock-price&ai=import';
    try {
        await page.goto(base.origin+'/wp-login.php?redirect_to='+encodeURIComponent(workspace));
        const login=await page.request.post(base.origin+'/wp-login.php',{form:{log:process.env.SDD_STAFF_TEST_USER,pwd:process.env.SDD_STAFF_TEST_PASSWORD,'wp-submit':'Log In',redirect_to:workspace,testcookie:'1'},maxRedirects:0});
        assert.ok([302,303].includes(login.status()));
        const restricted=await page.goto(base.origin+'/wp-admin/edit.php?post_type=product',{waitUntil:'domcontentloaded'});
        assert.ok(restricted.status()===403||!page.url().includes('/wp-admin/edit.php'),'preparation capability does not grant WooCommerce product editor access');
        await page.goto(workspace,{waitUntil:'domcontentloaded'});
        await page.getByRole('heading',{name:'นำเข้าราคาด้วย AI'}).waitFor();
        assert.equal(await page.getByRole('link',{name:'ตั้งค่าการปรับราคา'}).count(),0);
        assert.equal(await page.getByRole('link',{name:'นำเข้าโปรชั่วคราว'}).count(),0);
        assert.equal(await page.getByRole('radio',{name:'โปรชั่วคราว'}).count(),0);
        await page.locator('input[type=file]').setInputFiles({name:'staff-browser.csv',mimeType:'text/csv',buffer:Buffer.from('SKU,new_price,name\n'+process.env.SDD_STAFF_TEST_SKU+',1100,Staff fixture\n')});
        await page.getByText('อ่านตารางและเลือกคอลัมน์โดยตรง (ไม่ต้องใช้ AI)',{exact:false}).click();
        await page.getByText('ยืนยันอัปโหลดไฟล์ซ้ำ',{exact:false}).click();
        await page.getByRole('button',{name:'วิเคราะห์ไฟล์ →'}).click();
        await page.getByRole('button',{name:'ยืนยันรายการนี้',exact:true}).click({timeout:30000});
        await page.getByRole('button',{name:'ดูสรุป 1 รายการ'}).click();
        await page.getByRole('heading',{name:'ตรวจสอบก่อนส่งอนุมัติ'}).waitFor();
        await page.getByRole('button',{name:'ส่งรายการเพื่ออนุมัติ'}).click();
        await page.waitForURL('**ai=jobs&price_job=*');await page.getByText('รออนุมัติ',{exact:true}).waitFor();
        assert.equal(await page.getByRole('button',{name:'ยืนยันอนุมัติ'}).count(),0);
        assert.equal(await page.getByRole('button',{name:'ย้อนราคากลับ'}).count(),0);
        assert.doesNotMatch(await page.locator('main').innerText(),/ประวัติการดำเนินการ/);
        const denied=await page.evaluate(async()=>{
            const cfg=window.SDD_CONFIG,id=new URLSearchParams(location.search).get('price_job');
            const paths=['approve','changes_requested','rejected','cancel','retry-sync','reconcile','rollback/preview','rollback/confirm','retry/preview','retry/confirm','reschedule/preview','reschedule/confirm','amend/preview','amend/confirm'].map(action=>'ai/price-jobs/'+id+'/'+action);
            paths.push('ai/price-rules','ai/price-controls');
            const detail=await fetch(cfg.api+'ai/price-jobs/'+id,{headers:{'X-WP-Nonce':cfg.nonce}}).then(response=>response.json());
            paths.push('ai/imports/'+detail.draft_id+'/confirm','ai/imports/'+detail.draft_id+'/rollback');
            return Promise.all(paths.map(async path=>{
                const response=await fetch(cfg.api+path,{method:'POST',headers:{'X-WP-Nonce':cfg.nonce,'Content-Type':'application/json'},body:JSON.stringify({version:1,confirmed:true,reason:'Staff denied test'})});
                return response.status;
            }));
        });
        assert.deepEqual(denied,Array(18).fill(403));
        const nonceDenied=await page.evaluate(async()=>{
            const cfg=window.SDD_CONFIG;
            const response=await fetch(cfg.api+'ai/price-jobs',{headers:{'X-WP-Nonce':'invalid-fixture-nonce'}});
            return response.status;
        });
        assert.equal(nonceDenied,403,'invalid REST nonce rejected');
        const guest=await browser.newContext();
        try {
            const anonymous=await guest.request.get(base.origin+'/wp-json/sdd/v1/ai/price-jobs');
            assert.ok([401,403].includes(anonymous.status()),'unauthenticated reads denied');
        } finally {await guest.close();}
        await page.goto(base.origin+'/wp-admin/admin.php?page=sdd-stock-price&ai=rules');
        await page.getByRole('alert').getByText('คุณไม่มีสิทธิ์เปิดหน้านี้').waitFor();
        assert.equal(await page.getByRole('button',{name:'บันทึกกฎการปรับราคา'}).count(),0);
        console.log('PASS actual Staff submission and denied direct financial actions');
    }catch(error){console.error('Fixture URL:',page.url());console.error((await page.locator('body').innerText()).slice(0,1200));throw error;}
    finally{await browser.close();}
});
