const test=require('node:test');
const assert=require('node:assert/strict');
const base=new URL(process.env.SDD_TEST_BASE_URL||'http://127.0.0.1:18765');
if(!['127.0.0.1','localhost','[::1]'].includes(base.hostname))throw Error('Browser fixture must use loopback');
const configured=!!(process.env.SDD_TEST_USER&&process.env.SDD_TEST_PASSWORD&&process.env.SDD_TEST_MANAGEMENT_FIXTURES);
test('actual management states and reporting on an isolated WordPress fixture',{skip:!configured},async()=>{
    const {chromium}=require('playwright');
    const browser=await chromium.launch({headless:true});
    const page=await browser.newPage({viewport:{width:1280,height:900},acceptDownloads:true});
    try{
        const workspace=base.origin+'/wp-admin/admin.php?page=sdd-stock-price&ai=jobs';
        await page.goto(base.origin+'/wp-login.php?redirect_to='+encodeURIComponent(workspace));
        const login=await page.request.post(base.origin+'/wp-login.php',{form:{log:process.env.SDD_TEST_USER,pwd:process.env.SDD_TEST_PASSWORD,'wp-submit':'Log In',redirect_to:workspace,testcookie:'1'},maxRedirects:0});
        assert.ok([302,303].includes(login.status()));
        // Hold the actual list request briefly to inspect the loading state, then allow it.
        await page.route('**/ai/price-jobs?**',async route=>{
            await new Promise(resolve=>setTimeout(resolve,800));
            await route.continue();
        },{times:1});
        await page.goto(workspace,{waitUntil:'domcontentloaded'});
        await page.getByRole('status').getByText('กำลังโหลดรายการ…').waitFor();
        await page.getByRole('button',{name:'ค้นหา / รีเฟรช'}).waitFor();
        const states={pending_approval:'รออนุมัติ',scheduled:'ตั้งเวลาไว้',processing:'กำลังปรับราคา',needs_review:'ต้องตรวจสอบ',completed:'สำเร็จ',partial_success:'สำเร็จบางส่วน',failed:'ไม่สำเร็จ',cancelled:'ยกเลิก',changes_requested:'ส่งกลับแก้ไข',rejected:'ไม่อนุมัติ',superseded:'ถูกแทนที่',sync_pending:'ปรับราคาแล้ว · กำลังอัปเดตหน้าร้าน',sync_failed:'ปรับราคาแล้ว · ต้องตรวจสอบหน้าร้าน'};
        const fixtures=JSON.parse(process.env.SDD_TEST_MANAGEMENT_FIXTURES);
        for(const [state,label] of Object.entries(states)){
            assert.ok(fixtures[state],'Missing actual fixture for '+state);
            await page.goto(workspace+'&price_job='+encodeURIComponent(fixtures[state]),{waitUntil:'domcontentloaded'});
            await page.locator('main').getByRole('status').getByText(label,{exact:true}).waitFor();
            if(['failed','partial_success','needs_review'].includes(state))await page.getByText('ตรวจสอบรายการเพื่อดำเนินการใหม่',{exact:true}).waitFor();
            if(state==='pending_approval')await page.getByRole('button',{name:'ยืนยันอนุมัติ'}).waitFor();
            if(state==='partial_success'){
                assert.match(await page.locator('main').innerText(),/ปรับราคาแล้ว 1/);
                assert.match(await page.locator('main').innerText(),/ไม่สำเร็จ\/ต้องตรวจสอบ 1/);
                await page.getByLabel('สถานะสินค้า').selectOption('attention');
                assert.equal(await page.locator('main table tbody tr').count(),1);
                await page.getByLabel('ค้นหาสินค้าในชุด').fill('no-such-fixture');
                await page.getByText('ไม่พบสินค้าที่ตรงกับตัวกรอง').waitFor();
                await page.getByLabel('ค้นหาสินค้าในชุด').fill('');
                await page.getByLabel('สถานะสินค้า').selectOption('');
                if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-detail-partial.png',fullPage:true});
                await page.setViewportSize({width:320,height:820});
                assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,'Thai long product names reflow on narrow mobile viewport');
                await page.setViewportSize({width:1280,height:900});
                await page.getByRole('button',{name:'ตรวจสอบรายการเพื่อดำเนินการใหม่'}).click();
                await page.getByRole('heading',{name:'ลองดำเนินรายการที่ไม่สำเร็จใหม่'}).waitFor();
                await page.getByLabel('เหตุผล',{exact:true}).fill('Browser scheduled retry');
                await page.getByRole('radio',{name:'ตั้งเวลาปรับราคาล่วงหน้า'}).check();
                const future=new Date(Date.now()+86400000);
                await page.getByLabel('วันที่เริ่มใช้ราคาใหม่').fill(new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Bangkok',year:'numeric',month:'2-digit',day:'2-digit'}).format(future));
                await page.getByRole('button',{name:'ตรวจสอบสรุป'}).click();
                await page.getByRole('heading',{name:'ยืนยัน ลองดำเนินรายการที่ไม่สำเร็จใหม่'}).waitFor();
                await page.getByText('วันที่เริ่มใช้ราคาใหม่',{exact:false}).waitFor();
                await page.getByRole('button',{name:'กลับไปแก้ไข'}).click();
                await page.getByRole('button',{name:'กลับ',exact:true}).click();
            }
            if(state==='sync_pending'||state==='sync_failed')assert.match(await page.locator('main').innerText(),/ปรับราคาแล้ว 1/);
            if(state==='completed'){
                const [download]=await Promise.all([page.waitForEvent('download'),page.getByRole('button',{name:'ดาวน์โหลด CSV'}).click()]);
                assert.match(download.suggestedFilename(),/^price-job-.+\.csv$/);
            }
            if(process.env.SDD_AXE_SOURCE&&['partial_success','pending_approval','sync_failed'].includes(state)){
                await page.addScriptTag({path:process.env.SDD_AXE_SOURCE});
                const result=await page.evaluate(async()=>window.axe.run('.sdd-ai',{runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']}}));
                assert.deepEqual(result.violations.map(({id,nodes})=>({id,targets:nodes.map(n=>n.target)})),[],state+' WCAG findings');
            }
        }
        await page.goto(workspace,{waitUntil:'domcontentloaded'});
        await page.getByRole('button',{name:'ค้นหา / รีเฟรช'}).waitFor();
        await page.getByLabel('สถานะงานปรับราคา').selectOption('partial_success');
        await page.getByRole('button',{name:'ค้นหา / รีเฟรช'}).click();
        await page.getByRole('table').waitFor();
        assert.match(await page.getByRole('table').innerText(),/สำเร็จบางส่วน/);
        await page.route('**/ai/price-jobs?**',route=>route.abort('failed'),{times:1});
        await page.getByRole('button',{name:'ค้นหา / รีเฟรช'}).click();
        await page.getByRole('alert').waitFor();
        await page.goto(workspace.replace('ai=jobs','ai=rules'),{waitUntil:'domcontentloaded'});
        await page.getByRole('heading',{name:'กฎการปรับราคา'}).waitFor();
        const warning=page.getByLabel('เตือนเมื่อราคาเปลี่ยนถึง (%)');
        const original=Number(await warning.inputValue());
        const changed=original===31?32:31;
        await warning.fill(String(changed));
        await page.getByRole('button',{name:'บันทึกกฎการปรับราคา'}).click();
        await page.getByText('บันทึกกฎแล้ว',{exact:true}).waitFor();
        await page.getByText('ประวัติการเปลี่ยนกฎและการควบคุมงาน',{exact:true}).click();
        await page.getByText('เปลี่ยนกฎการปรับราคา',{exact:true}).first().waitFor();
        await page.getByText('เกณฑ์คำเตือน (%): '+original+' → '+changed,{exact:true}).waitFor();
        if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-rules-history.png',fullPage:true});
        await warning.fill(String(original));
        await page.getByRole('button',{name:'บันทึกกฎการปรับราคา'}).click();
        await page.getByText('บันทึกกฎแล้ว',{exact:true}).waitFor();
        console.log('PASS all 13 actual job status screens, item filters, scheduled retry preview, rules history, report download and loading/filter/error states');
        await page.goto(workspace.replace('ai=jobs','ai=settings'),{waitUntil:'domcontentloaded'});
        await page.getByRole('heading',{name:'การเชื่อมต่อ DGX Spark'}).waitFor();
        await page.getByRole('heading',{name:'ทดสอบทีละขั้นตอน'}).waitFor();
        await page.goto(workspace.replace('&ai=jobs',''),{waitUntil:'domcontentloaded'});
        await page.getByRole('heading',{name:'จัดการสินค้าและราคา'}).waitFor();
        await page.getByRole('link',{name:'✦ นำเข้าราคาด้วย AI'}).waitFor();
        const nav=page.getByRole('navigation',{name:'เมนูหลัก'});
        await nav.getByRole('button',{name:'ปฏิทินโปร'}).click();
        await page.getByRole('heading',{name:'ปฏิทินโปรชั่วคราว'}).waitFor();
        await nav.getByRole('button',{name:'Cloudflare Purge Cache'}).click();
        await page.getByRole('heading',{name:'Cloudflare Purge Cache'}).waitFor();
        await nav.getByRole('button',{name:'ตั้งค่า',exact:true}).click();
        await page.getByRole('heading',{name:'ตั้งค่าการใช้งาน'}).waitFor();
        await page.goto(workspace.replace('page=sdd-stock-price&ai=jobs','page=sdd-stock-price-debug'),{waitUntil:'domcontentloaded'});
        await page.getByRole('heading',{name:'Debug',exact:true}).waitFor();
        console.log('PASS original AI settings, catalog, promotion calendar, Cloudflare and system settings, and Debug navigation on Local');
    }catch(error){console.error('Fixture URL:',page.url());console.error((await page.locator('body').innerText()).slice(0,1600));throw error;}
    finally{await browser.close();}
});
