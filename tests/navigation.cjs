// Requires the disposable fixtures created by tests/flows.mjs.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const base='http://127.0.0.1:18491/';
const password=process.env.AIES_ADMIN_PASSWORD;
assert(password && process.env.AIES_DB==='aies_test');
const roles={
 admin:'10040506070809',management:'04050607080910',warehouse:'040708',supervisor:'040708',
 sales:'04',procurement:'0407',quality:'0708',csr:'040508',technician:'0506',hr:'06',
 manager:'04050609',maintenance:'09'
};
(async()=>{
 const browser=await chromium.launch({channel:'chrome'});
 try{
  const p=await browser.newPage();
  p.setDefaultTimeout(10000);
  const errors=[];
  p.on('pageerror',e=>errors.push(e.message));
  const wait=()=>p.locator('#progress[hidden]').waitFor({state:'attached'});
  const click=async selector=>{await p.locator(selector).click();await wait()};
  await p.goto(base);await wait();
  for(const view of ['01b','01f','03_admin','04','05','06','07','08','09','10']){
   assert.equal((await p.request.get(base+'index.php?view='+view)).status(),401);
  }
  await click('#registerLink');await click('#backToLoginLink');
  await click('#forgotLink');await click('#useRecoveryLink');await click('#backHelpLink');
  await click('#cantAccessEmailLink');await click('#backHelpLink');await click('#backLoginLink');
  for(const [role,codes] of Object.entries(roles)){
   await p.fill('#usernameInput',role==='admin'?role:'staff_'+role);
   await p.fill('#passwordInput',password+(role==='sales'?'x':''));
   await click('#loginSubmitBtn');
   const expected=codes.match(/../g);
   assert.equal(await p.locator('aside nav a').count(),expected.length+1,role);
   const cards=await p.locator('article').count();
   for(let i=0;i<cards;i++){
    const card=p.locator('article').nth(i);
    const code=await card.getAttribute('data-destination');
    await click('article button >> nth='+i);
    assert.equal(await p.locator('#root').getAttribute('data-screen'),code,role);
    assert.equal(await p.locator('main').count(),1);
    await click('aside nav a >> nth=0');
   }
   for(const [i,code] of expected.entries()){
    await click('aside nav a >> nth='+(i+1));
    assert.equal(await p.locator('#root').getAttribute('data-screen'),code,role);
    assert.equal(await p.locator('main').count(),1,role+' '+code);
    await click('aside nav a >> nth=0');
    assert.equal(await p.locator('#root').getAttribute('data-screen'),'03');
   }
   if(role==='sales')assert.equal((await p.request.get(base+'index.php?view=10')).status(),403);
   await click('.account');await click('dialog button:has-text("Log out")');
   assert.equal(await p.locator('#loginForm').count(),1);
   console.log(role,expected.length,'links and',cards,'cards passed');
  }
  assert.deepEqual(errors,[]);
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
