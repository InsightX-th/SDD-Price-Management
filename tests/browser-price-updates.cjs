/* Real authenticated browser test. Run only against an isolated loopback WordPress fixture. */
const test=require('node:test');
const assert=require('node:assert/strict');
const base=new URL(process.env.SDD_TEST_BASE_URL||'http://127.0.0.1:18765');
if (!['127.0.0.1','localhost','[::1]'].includes(base.hostname)) throw Error('Browser fixture must use loopback');
const configured=!!(process.env.SDD_TEST_USER&&process.env.SDD_TEST_PASSWORD&&process.env.SDD_TEST_SKU);
const root=base.origin;
async function auditAccessibility(page,label) {
    if(!process.env.SDD_AXE_SOURCE)return;
    if(!await page.evaluate(()=>!!window.axe))await page.addScriptTag({path:process.env.SDD_AXE_SOURCE});
    const findings=await page.evaluate(async()=>window.axe.run('.sdd-ai',{runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']}}));
    assert.deepEqual(findings.violations.map(({id,nodes})=>({id,targets:nodes.map(node=>node.target)})),[],label+' accessibility findings');
    const selectors=findings.incomplete.filter(issue=>issue.id==='color-contrast').flatMap(issue=>issue.nodes.map(node=>node.target[0]));
    if(selectors.length){
        const ratios=await page.evaluate(targets=>{
            const rgb=value=>(value.match(/[\d.]+/g)||[]).map(Number);
            const light=channels=>channels.slice(0,3).map(v=>v/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4).reduce((a,v,i)=>a+v*[.2126,.7152,.0722][i],0);
            return targets.map(selector=>{
                const node=document.querySelector(selector);
                if(node.matches(':disabled'))return {selector,disabled:true};
                const foreground=rgb(getComputedStyle(node).color);
                let parent=node,background;
                while(parent){
                    const candidate=rgb(getComputedStyle(parent).backgroundColor);
                    if(candidate.length===3||candidate[3]===1){background=candidate;break;}
                    parent=parent.parentElement;
                }
                const a=light(foreground),b=light(background||[255,255,255]);
                return {selector,ratio:(Math.max(a,b)+.05)/(Math.min(a,b)+.05)};
            });
        },selectors);
        for(const item of ratios)assert.ok(item.disabled||item.ratio>=4.5,'computed color contrast: '+JSON.stringify(item));
        console.log('PASS native control color contrast '+JSON.stringify(ratios));
    }
    console.log('PASS automated WCAG axe audit '+label+'; manual checks '+JSON.stringify(findings.incomplete.map(({id,nodes})=>({id,targets:nodes.map(node=>node.target)}))));
}
test('authenticated price import and scheduling on isolated WordPress',{skip:!configured},async()=>{
    const {chromium}=require('playwright');
    const browser=await chromium.launch({headless:true});
    const page=await browser.newPage({viewport:{width:1440,height:960},reducedMotion:'reduce'});
    page.on('pageerror',error=>console.error('Browser page error:',error.message));
    try {
        const workspace=root+'/wp-admin/admin.php?page=sdd-stock-price&ai=import';
        await page.goto(root+'/wp-login.php?redirect_to='+encodeURIComponent(workspace));
        const login=await page.request.post(root+'/wp-login.php',{form:{log:process.env.SDD_TEST_USER,pwd:process.env.SDD_TEST_PASSWORD,'wp-submit':'Log In',redirect_to:workspace,testcookie:'1'},maxRedirects:0});
        assert.ok(login.status()===302||login.status()===303,'fixture credentials accepted');
        await page.goto(workspace,{waitUntil:'domcontentloaded'});
        await page.getByRole('heading',{name:'นำเข้าราคาด้วย AI'}).waitFor();
        await auditAccessibility(page,'upload');
        const temporary=page.getByRole('radio',{name:'โปรชั่วคราว'});
        await temporary.check();
        assert.equal(await page.getByRole('radio',{name:'ตั้งเวลาปรับราคาล่วงหน้า'}).count(),0,'temporary promotion uses its existing start/end flow');
        await page.getByText('กำหนดวันเริ่มและวันสิ้นสุดของโปรแต่ละสินค้าในขั้นตรวจสอบและแก้ไข').waitFor();
        await page.getByRole('radio',{name:'ราคาปกติ เปลี่ยนราคาขายปกติ'}).check();
        for(const control of await page.locator('fieldset.ai-choice-group input[type=radio]').all()){
            const dimensions=await control.boundingBox();
            assert.ok(dimensions.width>=16&&dimensions.height>=16,'radio retains native visible target');
        }
        const date=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Bangkok',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date(Date.now()+86400000));
        await page.getByRole('radio',{name:'ตั้งเวลาปรับราคาล่วงหน้า'}).check();
        await page.getByLabel('วันที่เริ่มใช้ราคาใหม่').fill(date);
        if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-upload-schedule.png',fullPage:true});
        await page.setViewportSize({width:390,height:844});
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
        if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-upload-schedule-mobile.png',fullPage:true});
        await page.setViewportSize({width:1440,height:960});
        const source='SKU,new_price,name\n'+process.env.SDD_TEST_SKU+',1200,Browser Price Fixture\n';
        await page.locator('input[type=file]').setInputFiles({name:'browser-price.csv',mimeType:'text/csv',buffer:Buffer.from(source)});
        await page.getByText('อ่านตารางและเลือกคอลัมน์โดยตรง (ไม่ต้องใช้ AI)',{exact:false}).click();
        await page.getByText('ยืนยันอัปโหลดไฟล์ซ้ำ',{exact:false}).click();
        await page.getByRole('button',{name:'วิเคราะห์ไฟล์ →'}).click();
        await page.getByRole('button',{name:'ตรวจสอบสรุป 0 รายการ'}).waitFor({timeout:30000});
        assert.equal(await page.getByRole('radio',{name:'ตั้งเวลาปรับราคาล่วงหน้า'}).isChecked(),true,'selected upload execution mode survives extraction');
        assert.equal(await page.getByLabel('วันที่เริ่มใช้ราคาใหม่').inputValue(),date,'selected upload effective date survives extraction');
        assert.equal(await page.getByRole('button',{name:'ตรวจสอบสรุป 0 รายการ'}).isDisabled(),true);
        await page.getByRole('button',{name:'✓ ตรวจแล้วและถัดไป'}).click({timeout:30000});
        await page.getByRole('button',{name:'ตรวจสอบสรุป 1 รายการ'}).waitFor();
        await page.getByText('กำลังอ่านต้นฉบับ…').waitFor({state:'hidden'});
        await auditAccessibility(page,'row review');
        await page.getByLabel('ค้นหารายการ').fill('no-product-acceptance-fixture-match');
        await page.getByText('ไม่พบรายการที่ตรงกับตัวกรอง').waitFor();
        await page.getByLabel('ค้นหารายการ').fill('');
        await page.getByRole('radio',{name:'ตั้งเวลาปรับราคาล่วงหน้า'}).check();
        await page.getByLabel('วันที่เริ่มใช้ราคาใหม่').fill('2020-01-01');
        await page.getByRole('button',{name:'ตรวจสอบสรุป 1 รายการ'}).click();
        await page.getByRole('alert').waitFor();
        assert.equal(await page.getByRole('heading',{name:'ตรวจสอบก่อนยืนยัน'}).count(),0,'past date never reaches confirmation');
        await page.getByLabel('วันที่เริ่มใช้ราคาใหม่').fill(date);
        await page.getByText('ชื่อชุดและหมายเหตุ (ถ้ามี)',{exact:true}).click();
        await page.getByLabel('ชื่อชุดปรับราคา').fill('Browser fixture group');
        const [save]=await Promise.all([page.waitForResponse(response=>response.request().method()==='POST'&&response.url().includes('/price-settings')),page.getByRole('button',{name:'บันทึกการตั้งค่าแบบร่าง'}).click()]);assert.equal(save.status(),200);
        const draftId=await page.evaluate(async()=>{
            const cfg=window.SDD_CONFIG,response=await fetch(cfg.api+'ai/imports',{headers:{'X-WP-Nonce':cfg.nonce}});
            return (await response.json()).jobs.find(job=>job.name==='browser-price.csv'&&job.state==='review')?.id;
        });
        assert.ok(draftId,'persisted draft exists');
        await page.goto(workspace+'&draft='+encodeURIComponent(draftId));
        await page.getByRole('radio',{name:'ตั้งเวลาปรับราคาล่วงหน้า'}).waitFor();
        assert.equal(await page.getByLabel('วันที่เริ่มใช้ราคาใหม่').inputValue(),date);
        await page.getByRole('button',{name:'ตรวจสอบสรุป 1 รายการ'}).click();
        await page.getByRole('heading',{name:'ตรวจสอบก่อนยืนยัน'}).waitFor();
        await auditAccessibility(page,'confirmation');
        assert.equal(await page.getByRole('heading',{name:'ตรวจสอบก่อนยืนยัน'}).evaluate(el=>document.activeElement===el),true);
        assert.match(await page.locator('main').innerText(),/\+200\.00/);
        if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-review-desktop.png',fullPage:true});
        await page.setViewportSize({width:390,height:844});
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
        if(process.env.SDD_TEST_SCREENSHOTS)await page.screenshot({path:process.env.SDD_TEST_SCREENSHOTS+'/price-review-mobile.png',fullPage:true});
        for (const width of [320,720,768]) {
            await page.setViewportSize({width,height:900});
            assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false,'page reflows at '+width+' CSS pixels');
            assert.equal(await page.getByRole('button',{name:'ยืนยันการตั้งเวลาปรับราคา'}).isVisible(),true);
            const table=page.getByRole('region',{name:'ตารางข้อมูลที่เลื่อนได้'});
            await table.focus();
            assert.equal(await table.evaluate(el=>document.activeElement===el),true);
        }
        await page.setViewportSize({width:1440,height:960});
        await page.getByRole('button',{name:'กลับไปแก้ไข'}).click();
        await page.getByRole('button',{name:'ตรวจสอบสรุป 1 รายการ'}).waitFor();
        assert.equal(await page.getByRole('button',{name:'ตรวจสอบสรุป 1 รายการ'}).evaluate(el=>document.activeElement===el),true,'back restores focus to the review trigger');
        await page.getByRole('button',{name:'ตรวจสอบสรุป 1 รายการ'}).click();
        await page.getByRole('heading',{name:'ตรวจสอบก่อนยืนยัน'}).waitFor();
        await page.getByRole('button',{name:'กลับไปแก้ไข'}).focus();
        await page.keyboard.press('Tab');
        assert.equal(await page.getByRole('button',{name:'ยืนยันการตั้งเวลาปรับราคา'}).evaluate(el=>document.activeElement===el),true);
        // Lose the response after the real server has accepted the intent.
        let acceptedId;
        await page.route('**/price-submit',async route=>{
            const response=await route.fetch();assert.equal(response.status(),200);
            acceptedId=(await response.json()).id;await route.abort('failed');
        },{times:1});
        await page.getByRole('button',{name:'ยืนยันการตั้งเวลาปรับราคา'}).click();
        await page.getByRole('alert').waitFor();
        assert.ok(acceptedId);
        await page.getByRole('button',{name:'ยืนยันการตั้งเวลาปรับราคา'}).click();
        await page.waitForURL('**ai=jobs&price_job=*');
        assert.equal(new URL(page.url()).searchParams.get('price_job'),acceptedId,'idempotent retry finds already accepted job');
        await page.getByText('ตั้งเวลาไว้',{exact:true}).waitFor();
        await page.getByRole('heading',{name:'Browser fixture group'}).waitFor();
        await auditAccessibility(page,'scheduled detail');
        assert.doesNotMatch(await page.locator('main').innerText(),/ปรับราคาที่ WooCommerce แล้ว/);
        await page.reload();await page.getByText('ตั้งเวลาไว้',{exact:true}).waitFor();
        await page.getByRole('button',{name:'ยกเลิกการปรับราคาล่วงหน้า'}).click();
        await auditAccessibility(page,'cancel confirmation');
        await page.getByLabel('เหตุผล').fill('Isolated browser test');
        await page.getByRole('button',{name:'ยืนยัน',exact:true}).click();
        await page.locator('main').getByRole('status').getByText('ยกเลิก',{exact:true}).waitFor();
        await page.getByRole('button',{name:'กลับรายการ'}).click();
        await page.getByLabel('ค้นหารายการ').fill('no-job-acceptance-fixture-match');
        await page.getByRole('button',{name:'ค้นหา / รีเฟรช'}).click();
        await page.getByText('ไม่พบรายการปรับราคา').waitFor();
        console.log('PASS authenticated import, amount, responsive review, schedule persistence and cancellation');
        console.log('PASS zero actionable, invalid date, filter empty states, keyboard focus and lost-response replay');
    } catch(error) {console.error('Fixture URL:',page.url());console.error((await page.locator('body').innerText()).slice(0,1800));throw error;}
    finally {await browser.close();}
});
