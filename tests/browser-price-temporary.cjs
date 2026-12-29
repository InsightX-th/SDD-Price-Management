const test=require('node:test');
const assert=require('node:assert/strict');
const base=new URL(process.env.SDD_TEST_BASE_URL||'http://127.0.0.1:18765');
if(!['127.0.0.1','localhost','[::1]'].includes(base.hostname))throw Error('Browser fixture must use loopback');
const configured=!!(process.env.SDD_TEST_USER&&process.env.SDD_TEST_PASSWORD&&process.env.SDD_TEST_SKU&&process.env.SDD_TEST_DIRECT_PROGRESS);
test('temporary promotion option retains legacy upload and real Direct queue progress',{skip:!configured},async()=>{
    const {chromium}=require('playwright');
    const browser=await chromium.launch({headless:true});
    const page=await browser.newPage({viewport:{width:1440,height:950}});
    try{
        const workspace=base.origin+'/wp-admin/admin.php?page=sdd-stock-price&ai=import';
        await page.goto(base.origin+'/wp-login.php?redirect_to='+encodeURIComponent(workspace));
        const login=await page.request.post(base.origin+'/wp-login.php',{form:{log:process.env.SDD_TEST_USER,pwd:process.env.SDD_TEST_PASSWORD,'wp-submit':'Log In',redirect_to:workspace,testcookie:'1'},maxRedirects:0});
        assert.ok([302,303].includes(login.status()));
        await page.goto(workspace,{waitUntil:'domcontentloaded'});
        await page.getByRole('radio',{name:'โปรชั่วคราว'}).check();
        assert.equal(await page.getByRole('radio',{name:'ตั้งเวลาปรับราคาล่วงหน้า'}).count(),0);
        await page.getByText('กำหนดวันเริ่มและวันสิ้นสุดของโปรแต่ละสินค้าในขั้นตรวจสอบและแก้ไข').waitFor();
        if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-upload-temporary.png',fullPage:true});
        const filename='temporary-ui-fixture.csv';
        await page.locator('input[type=file]').setInputFiles({name:filename,mimeType:'text/csv',buffer:Buffer.from('SKU,Website Promo,Start,End\n'+process.env.SDD_TEST_SKU+',800,2026-12-23,2026-12-30\n')});
        await page.getByText('ยืนยันอัปโหลดไฟล์ซ้ำ',{exact:false}).click();
        const [created]=await Promise.all([page.waitForResponse(response=>response.request().method()==='POST'&&response.url().endsWith('/ai/imports')),page.getByRole('button',{name:'วิเคราะห์ไฟล์ →'}).click()]);
        assert.equal(created.status(),200);
        assert.equal((await created.json()).mode,'temporary');
        await page.getByRole('heading',{name:'สถานะทุกหน้า'}).waitFor();
        await page.getByText('รอประมวลผลเอกสาร',{exact:true}).first().waitFor();
        await page.locator('.ai-current-page').getByText(filename).waitFor();
        await page.locator('.ai-current-page').getByText('หน้า 1 · ลำดับ 1 จาก 1').waitFor();
        assert.match(await page.locator('.ai-page-progress-list').innerText(),/temporary-ui-fixture\.csv/);
        assert.doesNotMatch(await page.locator('main').innerText(),/รอ Gateway รับงาน/);
        if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-direct-progress.png',fullPage:true});
        await page.getByRole('button',{name:'ยกเลิกงาน'}).click();
        await page.getByText('ยกเลิกแล้ว · 0 / 1').waitFor();
        console.log('PASS temporary upload uses legacy type, Direct queue shows actual file/page and cancellation');
    }catch(error){console.error('Fixture URL:',page.url());console.error((await page.locator('body').innerText()).slice(0,2000));throw error;}
    finally{await browser.close();}
});
