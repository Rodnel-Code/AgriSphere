// Only run against a fresh, disposable local installation with bin/admin.php completed.
import assert from 'node:assert/strict';
const url='http://127.0.0.1:18491/index.php?r=';
const password=process.env.AIES_ADMIN_PASSWORD;
assert(password && process.env.AIES_DB==='aies_test');
let count=0;
function client(){
  let cookie='';
  return async function request(path,body,status=200,method=body?'POST':'GET'){
    const res=await fetch(url+path,{method,headers:{'Content-Type':'application/json','X-AIES':'1',cookie},body:JSON.stringify(body)});
    const data=await res.json();
    assert.equal(res.status,status,path+' '+JSON.stringify(data.error||data.data?.error));
    if(res.headers.has('set-cookie')) cookie=res.headers.get('set-cookie').split(';')[0];
    count++;
    return data.data;
  };
}
async function activate(name,temp){
  const c=client();
  await c('login',{identifier:name,password:temp||password});
  if(temp){
    await c('password',{current:temp,password,confirm:password});
    await c('login',{identifier:name,password});
  }
  const codes=await c('codes',{});
  assert.equal(codes.codes.length,5);
  await c('ack',{saved:true});
  await c('dashboard');
  return c;
}
await client()('me',undefined,401);
const admin=await activate('admin');
const roles=await admin('roles');
const clients={};
const employees={};
for(const role of roles){
  if(role.code==='admin') continue;
  const name='staff_'+role.code;
  const employee_no='EMP'+role.id;
  employees[role.code]=(await admin('employees',{full_name:name,employee_no,branch_id:1})).id;
  const data={username:name,employee_no,work_email:name+'@example.test',branch_id:1,role_id:role.id};
  if(role.code==='sales'){
    const reg=await client()('register',{...data,full_name:name,password,confirm:password});
    assert.equal((await admin('users&q='+name)).length,0);
    const [pendingReg]=await admin('registrations');
    assert.equal(pendingReg.id,reg.id);
    assert.equal(pendingReg.employee_match,true);
    const approved=await admin('approve&id='+reg.id,{});
    assert.equal(approved.mail_status,'unconfigured');
    const [salesUser]=await admin('users&q='+name);
    assert.equal(salesUser.id,approved.id);
    assert.equal(salesUser.can_resend,true);
    const resent=await admin('resend_account&id='+approved.id,{});
    assert.equal(resent.mail_status,'unconfigured');
    clients.sales=await activate(name);
  } else {
    let result=await admin('create_user',data);
    assert.equal(result.mail_status,'unconfigured');
    if(role.code==='warehouse'){
      const [whUser]=await admin('users&q='+name);
      assert.equal(whUser.can_resend,true);
      const resent=await admin('resend_account&id='+result.id,{});
      assert.equal(resent.mail_status,'unconfigured');
      assert.notEqual(resent.temporary_password,result.temporary_password);
      result=resent;
    }
    clients[role.code]=await activate(name,result.temporary_password);
    if(role.code==='warehouse'){
      const [whUser]=await admin('users&q='+name);
      assert.equal(whUser.can_resend,false);
    }
  }
}
const {sales,warehouse,procurement,quality,csr,manager,hr,technician,maintenance}=clients;
const customer_id=(await admin('customers',{name:'Customer',code:'C'})).id;
const supplier_id=(await admin('suppliers',{name:'Supplier',code:'S'})).id;
const product_id=(await admin('products',{name:'Machine',sku:'M',unit:'each',category:'equipment',expiry_tracked:true,serialized:true,warranty_months:12})).id;
const branch=(await admin('branches',{name:'East',code:'E',timezone_name:'UTC'})).id;
await sales('stock&branch='+branch,undefined,403);
await sales('users',undefined,403);
await admin('customers&id='+customer_id,{name:'Edited'},200,'PATCH');
assert.equal((await admin('customers&id='+customer_id)).name,'Edited');
const order=await sales('order',{product_id,customer_id,qty:2});
const po=await procurement('purchase',{supplier_id,expected_on:'2099-03-01',request_ids:[order.request_id]});
const receipt={po_line_id:po.po_line_id,qty:2,batch_no:'B1',expiry_on:'2099-05-12'};
await procurement('receive',receipt,403);
const received=await warehouse('receive',receipt);
await warehouse('receive',receipt,409);
assert.equal(Number((await sales('stock'))[0].available),0);
const checklist={packaging_ok:true,specifications_ok:true,functionality_ok:true,result:'approved'};
await quality('inspect&id='+received.id,checklist);
await warehouse('pack&id='+order.id,{});
await warehouse('dispatch&id='+order.id,{serials:['SN1','SN2']});
await warehouse('dispatch&id='+order.id,{},409);
await warehouse('deliver&id='+order.id,{});
const ticket=await csr('ticket',{customer_id,serial_no:'SN1',problem:'Repair'});
const exception=await csr('ticket',{customer_id,serial_no:'unknown',problem:'Repair'});
await manager('warranty&id='+exception.id,{decision:'reject'});
assert.equal((await csr('tickets&id='+exception.id)).coverage,'non_warranty');
const tech=await hr('technicians',{employee_id:employees.technician});
const time=ms=>new Date(Date.now()+ms).toISOString().slice(0,19).replace('T',' ');
const shift={technician_id:tech.id,starts_at:time(3600000),ends_at:time(14400000)};
await hr('technician_shifts',shift);
const asset=await maintenance('assets',{code:'V',name:'Truck',asset_type:'vehicle',interval_days:90,next_due_on:'2099-01-01'});
await manager('requirements&id='+ticket.id,{estimated_minutes:60,skill_ids:[]});
const {suggestion}=await manager('suggest&id='+ticket.id);
assert.equal(suggestion.vehicle_id,asset.id);
const visit=await manager('assign&id='+ticket.id,suggestion);
await technician('start_visit&id='+visit.id,{});
await technician('report&id='+visit.id,{work_result:'Complete'});
await csr('close_ticket&id='+ticket.id,{});
const work=await maintenance('open_work&id='+asset.id,{});
await maintenance('close_work&id='+work.id,{completed_on:time(0).slice(0,10),work_performed:'Service'});
const complaint=await csr('complaint',{ticket_id:ticket.id,customer_id,batch_id:received.batch_id,issue:'Seal'});
const nc=await quality('nonconformance&id='+complaint.id,{details:'Seal'});
await quality('resolve&id='+nc.id,{});
await csr('close_complaint&id='+complaint.id,{});
for(const r of ['users','products','audit_events','stock','sales_lines','stock_movements','work_orders','receipts','visits','tickets','nonconformances','purchase_lines','sold_units','reservations','notifications','service_reports']) await admin(r);
const transferPo=await procurement('purchase',{product_id,supplier_id,qty:4,expected_on:'2099-03-01'});
const second=await warehouse('receive',{...receipt,po_line_id:transferPo.po_line_id,batch_no:'B2'});
await quality('inspect&id='+second.id,checklist);
const transfer=await warehouse('transfer',{destination_id:branch,batch_id:second.batch_id,qty:1});
await warehouse('send_transfer&id='+transfer.id,{});
const warehouseUser=(await admin('users&q=staff_warehouse'))[0];
await admin('branch_grants',{user_id:warehouseUser.id,branch_id:branch,access_level:'work'});
await warehouse('receive_transfer&branch='+branch+'&id='+transfer.id,{});
await warehouse('receive_transfer&branch='+branch+'&id='+transfer.id,{},409);
assert.equal(Number((await warehouse('stock&branch='+branch))[0].available),1);
const near=await warehouse('receive',{...receipt,po_line_id:transferPo.po_line_id,batch_no:'B3',expiry_on:time(86400000).slice(0,10)});
await quality('inspect&id='+near.id,checklist,422);
await quality('inspect&id='+near.id,{...checklist,result:'rejected',rejection_reason:'Near expiry'});
const ret=(await warehouse('supplier_returns'))[0];
await warehouse('return&id='+ret.id,{});
const help=await client()('help',{submitted_name:'staff_sales',employee_no:'EMP'+roles.find(x=>x.code==='sales').id,role_id:roles.find(x=>x.code==='sales').id,branch_id:1,contact_email:'example@gmail.com'});
assert(help.submitted);
const reset=(await admin('reset_requests'))[0];
const tmp=await admin('temporary&id='+reset.user_id,{request_id:reset.id,id_checked:true,identity_verified:true});
const resetClient=client();
await resetClient('login',{identifier:'staff_sales',password:tmp.temporary_password});
await resetClient('password',{current:tmp.temporary_password,password,confirm:password});
await resetClient('login',{identifier:'staff_sales',password});
const saved=await resetClient('codes',{});
await resetClient('ack',{saved:true});
await resetClient('recover',{identifier:'staff_sales',code:saved.codes[0]});
await resetClient('password',{password:password+'x',confirm:password+'x'});
await resetClient('recover',{identifier:'staff_sales',code:saved.codes[0]},401);
for(let i=0;i<5;i++) await resetClient('login',{identifier:'staff_sales',password:'wrong'},401);
await resetClient('login',{identifier:'staff_sales',password:password+'x'},401);
await admin('unlock&id='+reset.user_id,{});
await resetClient('login',{identifier:'staff_sales',password:password+'x'});
await admin('suppliers&id='+supplier_id,{},200,'DELETE');
await sales('me',undefined,401);
await resetClient('logout',{});
await resetClient('me',undefined,401);
console.log(count+' HTTP checks passed');
