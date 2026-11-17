const assert = require('node:assert/strict'), path = require('node:path'), os = require('node:os');
const {chromium} = require(path.join(process.env.QSL_NODE_MODULES, 'playwright'));
// Request page: the language is picked inside the form (no header menu there); the box reads "Language" until then.
const pick = async (page, code) => { await page.locator('#oqrsLanguage').selectOption(code); };
(async () => {
 const browser = await chromium.launch({headless:true,channel:'chrome'});
 try {
  for (const [locale, expected] of [['zh-TW','zh'],['en-GB','en'],['ja-JP','ja'],['fr-CA','fr'],['ru-RU','ru'],['de-DE','zh']]) {
   const page = await browser.newPage({locale,viewport:{width:390,height:900}}), errors=[]; let submitted;
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/api/**',route=>{
    if(new URL(route.request().url()).searchParams.get('action')==='match')return route.fulfill({json:{data:{matched:true,timezone:'UTC',utc:'2026-01-01 12:00:00'}}});
    if(route.request().method()==='POST') submitted=route.request().postDataJSON();
    return route.fulfill({json:{data:route.request().url().includes('site.php')?{site_name:'BA1TEST'}:{stations:[{station_id:1,station_callsign:'BA1TEST'}]}}});
   });
   await page.goto('http://127.0.0.1:8090/request');
   await page.locator('#oqrsManual').click(); // the full form (QSO not in the log)
   await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
   assert.equal(await page.evaluate(()=>QslI18n.language),expected);
   // not chosen yet: the box reads "Language", the page follows the browser; no header language menu on this page
   assert.equal(await page.locator('#oqrsLanguage').inputValue(),'');
   assert.equal(await page.$eval('#oqrsLanguage',s=>s.options[s.selectedIndex].textContent),'Language');
   assert.deepEqual(await page.$$eval('#oqrsLanguage option:not([value=""])',o=>o.map(x=>x.textContent)),['中文','English','日本語','Français','Русский']);
   assert.equal(await page.locator('#languageToggle').count(),0);
   await page.locator('#oqrsCallsign').fill('JA1ABC');
   await page.locator('#oqrsAddress').fill('私人地址 Paris 東京 Москва');
   await page.locator('#oqrsDateTimeYear').pressSequentially('202601011200');
   await page.locator('#oqrsFrequency').fill('14.074'); await page.locator('#oqrsMode').fill('SSB');
   for(const language of ['en','ja','fr','ru','zh']) {
    await pick(page, language);
    assert.equal(await page.locator('#oqrsAddress').inputValue(),'私人地址 Paris 東京 Москва');
    // the dictionary for a new language is downloaded first, so wait for the heading to follow
    await page.waitForFunction(code=>QslI18n.language===code&&document.querySelector('h1')?.textContent===QslI18n.t('来卡申请'),language);
   }
   await pick(page, expected);
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-i18n-${expected}.png`),fullPage:true});
   assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
   await page.locator('#oqrsSubmit').click();
   await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
   assert.equal(submitted.language,expected); assert.deepEqual(errors,[]);
   await page.reload(); assert.equal(await page.evaluate(()=>QslI18n.language),expected);
   await page.close();
  }
  console.log('PASS: five locales, regional matching, Chinese fallback, live selector, field preservation, request language, persistence, mobile layout. Mock APIs only.');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
