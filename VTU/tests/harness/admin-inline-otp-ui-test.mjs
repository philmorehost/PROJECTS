import fs from 'node:fs';import vm from 'node:vm';import assert from 'node:assert/strict';
assert.equal(
 fs.readFileSync('VTU/DGV7.0-SAAS/asset/bc-admin-inline-otp.js','utf8'),
 fs.readFileSync('VTU/DGV7.0-NON-SAAS/asset/bc-admin-inline-otp.js','utf8'),
 'Edition parity: asset/bc-admin-inline-otp.js'
);
for(const edition of ['SAAS','NON-SAAS']){
 const source=fs.readFileSync(`VTU/DGV7.0-${edition}/asset/bc-admin-inline-otp.js`,'utf8');
 for(const result of ['success','error','invalid-json']){
  let click,resolve,requests=0;const status={setAttribute(){},textContent:''};
  const fields={_csrf_token:{value:'csrf'},sec_pin:{value:'private'},sec_factor:{value:'123456'},reason:{value:'keep reason'}};
  const form={action:'/admin/decision',elements:{namedItem(n){return fields[n];}},appendChild(el){fields[el.name]=el;}};
  const reviewFields={sec_factor:{value:'keep review code'}};const reviewForm={elements:{namedItem(n){return reviewFields[n];}},appendChild(el){reviewFields[el.name]=el;}};
  const button={disabled:false,closest(){return form;},after(){},addEventListener(_,fn){click=fn;}};
  class FormData{data=new Map();set(k,v){this.data.set(k,v);}}
  vm.runInNewContext(source,{document:{querySelectorAll(selector){return selector.startsWith('button')?[button]:[{form},{form:reviewForm}];},createElement(tag){return tag==='p'?status:{};}},FormData,Error,SyntaxError,fetch:async(url,opts)=>{
   requests++;assert.equal(url,form.action);assert.deepEqual([...opts.body.data.keys()],['_csrf_token','sec33_send_code']);assert.equal(opts.headers['X-Requested-With'],'XMLHttpRequest');
   await new Promise(r=>resolve=r);return {ok:true,json:async()=>{if(result==='invalid-json')throw new SyntaxError('html');return {status:result,message:'Refused'};}};
  }});
  let prevented=0;const event={preventDefault(){prevented++;}};const promise=click(event);await click(event);assert.equal(requests,1);resolve();await promise;
  assert.equal(prevented,2);assert.equal(button.disabled,false);assert.equal(fields.sec_pin.value,'private');assert.equal(fields.sec_factor.value,'123456');assert.equal(fields.reason.value,'keep reason');
  if(result==='success'){assert.equal(button.textContent,'SENT');assert.equal(fields.factor_method.value,'email');assert.equal(reviewFields.factor_method.value,'email');assert.equal(reviewFields.sec_factor.value,'keep review code');}else assert.equal(fields.factor_method,undefined);
 }

 // Delegated click + capture submit + Swal modal alert + OTP focus for SPA/modal buttons
 const docListeners = new Map();
 const swalCalls = [];
 let focused = false;
 const statusEl = { setAttribute(){}, getAttribute(){ return null; }, textContent: '', className: '' };
 const lateFields = {
  _csrf_token: { value: 'csrf2' },
  sec_pin: { value: '9999' },
  sec_factor: { value: '', focus(){ focused = true; } }
 };
 const lateForm = { action: '/bc-spadmin/VendorRegistrations.php', elements: { namedItem(n){ return lateFields[n]; } }, appendChild(el){ lateFields[el.name] = el; } };
 const lateBtn = {
  name: 'sec33_send_code',
  type: 'submit',
  disabled: false,
  textContent: 'Email me a code instead',
  closest(sel){ return sel === 'form' ? lateForm : (sel.includes('sec33_send_code') ? lateBtn : null); },
  after(){},
  addEventListener(){}
 };
 const winObj = {
  Swal: {
   fire(opts){ swalCalls.push(opts); return Promise.resolve({ isConfirmed: true }); }
  },
  bcUnlockForm(){}
 };
 class FormData2{ data = new Map(); set(k,v){ this.data.set(k,v); } }
 vm.runInNewContext(source, {
  window: winObj,
  location: { href: 'https://example.test/bc-spadmin/VendorRegistrations.php' },
  document: {
   addEventListener(type, fn){ docListeners.set(type, fn); },
   removeEventListener(){},
   querySelectorAll(){ return []; },
   createElement(tag){ return tag === 'p' ? statusEl : {}; }
  },
  FormData: FormData2,
  Error,
  SyntaxError,
  fetch: async (url, opts) => {
   assert.equal(url, '/bc-spadmin/VendorRegistrations.php');
   assert.equal(opts.headers['X-Requested-With'], 'XMLHttpRequest');
   return { ok: true, json: async () => ({ status: 'success', message: 'OTP SENT' }) };
  }
 });
 let subPrevented = false, subStopped = false;
 await docListeners.get('submit')({
  target: lateForm,
  submitter: lateBtn,
  preventDefault(){ subPrevented = true; },
  stopPropagation(){ subStopped = true; },
  stopImmediatePropagation(){}
 });
 await new Promise(r => setTimeout(r, 0));
 assert.equal(subPrevented, true);
 assert.equal(subStopped, true);
 assert.equal(lateBtn.type, 'button');
 assert.equal(lateBtn.textContent, 'SENT');
 assert.equal(lateFields.factor_method.value, 'email');
 assert.equal(swalCalls.length, 1);
 assert.equal(swalCalls[0].icon, 'success');
 assert.equal(focused, true);
}
console.log('Administrative inline OTP: both editions preserve input, send only CSRF/purpose, block duplicates, intercept SPA/submitter clicks, show modal alert and retain error state.');
