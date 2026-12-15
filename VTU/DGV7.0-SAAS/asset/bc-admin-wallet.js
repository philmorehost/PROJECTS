(function(){
if(window.bcAdminWalletLoaded && !window.__pkAdmSpaMounting)return;window.bcAdminWalletLoaded=true;
if(typeof document.removeEventListener==='function'){
 if(window.__bcAdminWalletClick)document.removeEventListener('click',window.__bcAdminWalletClick);
 if(window.__bcAdminWalletSubmit)document.removeEventListener('submit',window.__bcAdminWalletSubmit);
 if(window.__bcAdminWalletInput)document.removeEventListener('input',window.__bcAdminWalletInput);
 if(window.__bcAdminWalletChange)document.removeEventListener('change',window.__bcAdminWalletChange);
}
/* Inline privileged actions: OTP requests carry only CSRF and purpose. */
const setStatusMessage=function(form,msg,tone,opts){
 const status=typeof form.querySelector==='function'?form.querySelector('[data-wallet-status]'):null;
 const secStatus=opts&&opts.security&&typeof form.querySelector==='function'?form.querySelector('[data-security-status]'):null;
 const bottom=typeof form.querySelector==='function'?form.querySelector('#product-status-span'):null;
 const targets=secStatus?[secStatus]:(status?[status]:(bottom?[bottom]:[]));
 for(const el of targets){
  if(!el)continue;
  el.textContent=msg;
  if(el.classList){
   el.classList.remove('text-success','text-danger','text-muted','fw-bold');
   if(tone==='success')el.classList.add('text-success','fw-bold');
   else if(tone==='error')el.classList.add('text-danger','fw-bold');
   else el.classList.add('text-muted','fw-bold');
  }
 }
};
const setRefundStatus=function(form,msg,tone){
 const el=form&&typeof form.querySelector==='function'?form.querySelector('[data-refund-lookup-status]'):null;
 if(!el)return;
 el.textContent=msg||'';
 if(el.classList){
  el.classList.remove('text-success','text-danger','text-muted','text-primary');
  if(!msg)return;
  if(tone==='success')el.classList.add('text-success');
  else if(tone==='error')el.classList.add('text-danger');
  else if(tone==='info')el.classList.add('text-primary');
  else el.classList.add('text-muted');
 }
};
const getTypeValue=function(form){
 if(!form||!form.elements)return '';
 const checked=typeof form.querySelector==='function'?form.querySelector('input[name="type"]:checked'):null;
 if(checked)return String(checked.value||'').toLowerCase();
 const sel=typeof form.querySelector==='function'?form.querySelector('select[name="type"]'):null;
 if(sel)return String(sel.value||'').toLowerCase();
 return '';
};
const setTypeValue=function(form,val){
 if(!form||typeof form.querySelectorAll!=='function')return;
 const controls=form.querySelectorAll('input[name="type"],select[name="type"]');
 for(const r of controls){
  if(r.tagName==='INPUT'&&r.type==='radio')r.checked=(r.value===val);
  else if(r.tagName==='SELECT')r.value=val;
 }
};
const getRecipientField=function(form){
 if(!form||!form.elements)return null;
 return form.elements.user||form.elements.identifier||null;
};
const syncRefundRecipientCheck=function(form){
 const verified=form&&form._lastVerifiedRefund;
 if(!verified||!verified.eligible)return;
 const recipientEl=getRecipientField(form);
 const current=recipientEl?String(recipientEl.value||'').trim().toLowerCase():'';
 const expected=String(verified.username||'').trim().toLowerCase();
 if(!current||current===expected){
  form._refundRecipientMismatch=false;
  setRefundStatus(form,verified.message,'success');
 }else{
  form._refundRecipientMismatch=true;
  setRefundStatus(form,'Matched '+verified.username+' ('+verified.amount_formatted+'), but recipient is set to '+recipientEl.value.trim()+'. Match recipient to '+verified.username+' before refunding.','error');
 }
};
const clearRefundAutoFill=function(form,keepStatus){
 if(!form||!form.elements)return;
 form._lastVerifiedRefund=null;
 form._refundRecipientMismatch=false;
 form._refundBlockedReason='';
 const amt=form.elements.amount;
 if(amt){
  amt.readOnly=false;
  if(amt.dataset.autoFilled==='1'){
   amt.value='';
   amt.dataset.autoFilled='0';
  }
 }
 if(!keepStatus)setRefundStatus(form,'','muted');
};
const lookupRefundReference=async function(form,rawRef){
 if(!form||!form.elements)return;
 const refValue=String(rawRef||'').trim();
 if(form._refundLookupAbort&&typeof form._refundLookupAbort.abort==='function'){
  try{form._refundLookupAbort.abort();}catch(e){}
 }
 if(!refValue){
  clearRefundAutoFill(form,getTypeValue(form)==='refund');
  if(getTypeValue(form)==='refund'){
   setRefundStatus(form,'Enter or paste the original transaction reference to auto-fill the debited amount.','muted');
  }
  return;
 }
 const csrf=form.elements._csrf_token;
 if(!csrf||!csrf.value){
  setRefundStatus(form,'Security token missing. Refresh the page and try again.','error');
  return;
 }
 const controller=typeof AbortController!=='undefined'?new AbortController():null;
 form._refundLookupAbort=controller;
 setRefundStatus(form,'Looking up transaction reference…','info');
 const data=new FormData();
 data.set('_csrf_token',csrf.value);
 data.set('lookup_refund_reference','1');
 data.set('original_reference',refValue);
 const targetChecked=typeof form.querySelector==='function'?form.querySelector('input[name="target"]:checked'):null;
 if(targetChecked)data.set('target',targetChecked.value);
 if(form.elements.vid&&form.elements.vid.value)data.set('vid',form.elements.vid.value);
 try{
  const fetchOpts={method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}};
  if(controller)fetchOpts.signal=controller.signal;
  const response=await fetch(form.action||location.href,fetchOpts);
  const json=await response.json();
  const refInput=form.elements.original_reference;
  if(!refInput||String(refInput.value||'').trim()!==refValue)return;
  if(json&&json.status==='success'&&json.eligible){
   form._lastVerifiedRefund=json;
   form._refundBlockedReason='';
   setTypeValue(form,'refund');
   refInput.required=true;
   if(form.elements.amount){
    form.elements.amount.value=json.amount;
    form.elements.amount.readOnly=true;
    form.elements.amount.dataset.autoFilled='1';
   }
   if(form.elements.vid&&json.vendor_id&&(!form.elements.vid.value||form.elements.vid.value==='0')){
    form.elements.vid.value=String(json.vendor_id);
   }
   const recipientEl=getRecipientField(form);
   if(recipientEl&&String(recipientEl.value||'').trim()===''){
    recipientEl.value=json.username||'';
    if(recipientEl.id==='share-fund-user'&&typeof window.adminConfirmUser==='function'){
     window.adminConfirmUser();
    }
   }
   syncRefundRecipientCheck(form);
  }else{
   clearRefundAutoFill(form,true);
   const errMsg=(json&&json.message)?json.message:'Could not verify transaction reference.';
   form._refundBlockedReason=errMsg;
   setRefundStatus(form,errMsg,'error');
  }
 }catch(error){
  if(error&&error.name==='AbortError')return;
  clearRefundAutoFill(form,true);
  setRefundStatus(form,'Could not verify reference right now. Check connection and try again.','error');
 }
};
const syncTypeUi=function(form,opts){
 if(!form||!form.elements)return;
 const typeVal=getTypeValue(form);
 const refInput=form.elements.original_reference;
 const isRefund=(typeVal==='refund');
 if(refInput)refInput.required=isRefund;
 const wrap=typeof form.querySelector==='function'?form.querySelector('[data-refund-ref-wrap]'):null;
 if(wrap&&wrap.classList){
  wrap.classList.toggle('p-3',isRefund);
  wrap.classList.toggle('rounded-3',isRefund);
  wrap.classList.toggle('border',isRefund);
  wrap.classList.toggle('border-primary',isRefund);
  wrap.classList.toggle('bg-light',isRefund);
 }
 if(isRefund){
  if(refInput&&String(refInput.value||'').trim()!==''){
   lookupRefundReference(form,refInput.value);
  }else{
   setRefundStatus(form,'Enter or paste the original transaction reference to auto-fill the debited amount.','muted');
   if(opts&&opts.focusRef&&refInput&&typeof refInput.focus==='function'){
    try{refInput.focus();}catch(e){}
   }
  }
 }else{
  clearRefundAutoFill(form,false);
 }
};
const onInput=function(event){
 const target=event&&event.target;
 if(!target||!target.form||typeof target.form.matches!=='function'||!target.form.matches('[data-admin-wallet]'))return;
 const form=target.form;
 if(target.name==='original_reference'){
  const val=String(target.value||'').trim();
  if(val!==''&&getTypeValue(form)!=='refund'){
   setTypeValue(form,'refund');
   if(form.elements.original_reference)form.elements.original_reference.required=true;
  }
  if(form._refundLookupTimer)clearTimeout(form._refundLookupTimer);
  form._refundLookupTimer=setTimeout(function(){lookupRefundReference(form,target.value);},val===''?0:280);
 }else if(target.name==='user'||target.name==='identifier'){
  if(getTypeValue(form)==='refund'&&form._lastVerifiedRefund){
   syncRefundRecipientCheck(form);
  }
 }
};
const onChange=function(event){
 const target=event&&event.target;
 if(!target||!target.form||typeof target.form.matches!=='function'||!target.form.matches('[data-admin-wallet]'))return;
 const form=target.form;
 if(target.name==='type'){
  syncTypeUi(form,{focusRef:true});
 }else if(target.name==='original_reference'){
  if(form._refundLookupTimer)clearTimeout(form._refundLookupTimer);
  lookupRefundReference(form,target.value);
 }else if(target.name==='user'||target.name==='identifier'){
  if(getTypeValue(form)==='refund'&&form._lastVerifiedRefund){
   syncRefundRecipientCheck(form);
  }
 }else if(target.name==='vid'||target.name==='target'){
  const refInput=form.elements.original_reference;
  if(getTypeValue(form)==='refund'&&refInput&&String(refInput.value||'').trim()!==''){
   lookupRefundReference(form,refInput.value);
  }
 }
};
const onClick=async function(event) {
 const target=event&&event.target;
 const button=target&&typeof target.closest==='function'?target.closest('[data-security-send]'):null;if(!button||button.disabled)return;
 const form=typeof button.closest==='function'?button.closest('form'):null;
 const csrf=form&&form.elements?form.elements._csrf_token:null;
 if(!form||!csrf||!csrf.value){if(form)setStatusMessage(form,'Security token missing. Refresh the page and try again.','error',{security:true});return;}
 const data=new FormData();data.set('_csrf_token',csrf.value);data.set(button.dataset.securitySend,'1');
 button.disabled=true;const label=button.textContent;setStatusMessage(form,'Sending…','info',{security:true});
 try{
  const response=await fetch(form.action||location.href,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}});
  const json=await response.json();
  const ok=json&&json.status==='success';
  const msg=ok&&json.message==='SENT'?'SENT':(json&&json.message?json.message:'Could not send code.');
  setStatusMessage(form,msg,ok?'success':'error',{security:true});
  button.textContent=ok?'SENT':label;
  if(ok && form.elements.factor_method)form.elements.factor_method.value='email';
 }catch(error){button.textContent=label;setStatusMessage(form,'Could not send code. Try again.','error',{security:true});}finally{button.disabled=false;}
};
const onSubmit=async function(event){
 const form=event&&event.target;if(!form||typeof form.matches!=='function'||!form.matches('[data-admin-wallet],[data-channel-policy],[data-bc-settings-unlock]'))return;
 event.preventDefault();if(form.dataset.busy==='1')return;
 if(form.matches('[data-admin-wallet]')&&getTypeValue(form)==='refund'){
  if(form._refundRecipientMismatch){
   const mismatchMsg='Recipient username does not match the referenced transaction.';
   setStatusMessage(form,mismatchMsg,'error');
   if(typeof window.Swal!=='undefined'&&typeof window.Swal.fire==='function'){
    window.Swal.fire({title:'Recipient Mismatch',text:mismatchMsg,icon:'warning',confirmButtonText:'OK'});
   }
   return;
  }
  if(form._refundBlockedReason){
   setStatusMessage(form,form._refundBlockedReason,'error');
   if(typeof window.Swal!=='undefined'&&typeof window.Swal.fire==='function'){
    window.Swal.fire({title:'Refund Blocked',text:form._refundBlockedReason,icon:'warning',confirmButtonText:'OK'});
   }
   return;
  }
 }
 const button=event.submitter||(typeof form.querySelector==='function'?form.querySelector('button[type="submit"],button:not([type]),input[type="submit"]'):null);
 if(!button)return;
 const data=new FormData(form);
 if(button.name)data.set(button.name,button.value||'1');
 const isSettingsUnlock=!!((typeof form.hasAttribute==='function'&&form.hasAttribute('data-bc-settings-unlock'))||button.name==='gauth-unlock');
 form.dataset.busy='1';button.disabled=true;setStatusMessage(form,'Verifying and saving…','info');
 try{
  const response=await fetch(form.action||location.href,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}});
  const contentType=(response.headers&&typeof response.headers.get==='function')?(response.headers.get('content-type')||''):'';
  if(response.redirected&&contentType.indexOf('application/json')===-1){
   if(typeof window.location.assign==='function'){window.location.assign(response.url||window.location.href);}
   return;
  }
  const json=await response.json();
  setStatusMessage(form,json.message||'Could not confirm result. Check history before retrying.',json.status==='success'?'success':'error');
  if(json.status==='success'){
   for(const input of form.querySelectorAll('input[type=password],input[name=otp_code]'))input.value='';
   if(json.reload||isSettingsUnlock){
    button.dataset.complete='1';
    button.textContent='Unlocked — refreshing…';
    try{
     const nextUrl=new URL(window.location.href);
     nextUrl.searchParams.set('_unlocked',String(Date.now()));
     if(typeof window.location.replace==='function'){window.location.replace(nextUrl.toString());}
     else{window.location.href=nextUrl.toString();}
    }catch(navErr){
     if(typeof window.location.assign==='function')window.location.assign(window.location.href);
    }
    return;
   }
   if(json.next_nonce && form.elements && form.elements.wallet_request){
    form.elements.wallet_request.value=json.next_nonce;
    clearRefundAutoFill(form,false);
    if(form.elements.amount)form.elements.amount.value='';
    if(form.elements.original_reference){
     form.elements.original_reference.value='';
     form.elements.original_reference.required=(getTypeValue(form)==='refund');
    }
    const secStatus=typeof form.querySelector==='function'?form.querySelector('[data-security-status]'):null;
    if(secStatus)secStatus.textContent='';
    if(typeof window.Swal!=='undefined'&&typeof window.Swal.fire==='function'){
     window.Swal.fire({title:'Successful!',text:json.message,icon:'success',confirmButtonText:'OK'});
    }
    return;
   }
   button.dataset.complete='1';
   button.textContent='Saved — refresh before another action';
  }else if(typeof window.Swal!=='undefined'&&typeof window.Swal.fire==='function'&&json&&json.message){
   window.Swal.fire({title:'Processing Error!',text:json.message,icon:'error',confirmButtonText:'OK'});
  }
 }catch(error){setStatusMessage(form,'Result uncertain. Check transaction history before retrying; do not start a new request blindly.','error');}
 finally{
  form.dataset.busy='0';
  if(typeof window.bcUnlockForm==='function')window.bcUnlockForm(form);
  if(button.dataset.complete==='1'){
   button.disabled=true;
   button.textContent=isSettingsUnlock?'Unlocked — refreshing…':'Saved — refresh before another action';
  }else{
   button.disabled=false;
  }
 }
};
window.__bcAdminWalletClick=onClick;
window.__bcAdminWalletSubmit=onSubmit;
window.__bcAdminWalletInput=onInput;
window.__bcAdminWalletChange=onChange;
document.addEventListener('click',onClick);
document.addEventListener('submit',onSubmit);
document.addEventListener('input',onInput);
document.addEventListener('change',onChange);
if(typeof document.querySelectorAll==='function'){
 document.querySelectorAll('form[data-admin-wallet]').forEach(function(form){
  const refEl=form.elements?form.elements.original_reference:null;
  if(refEl&&String(refEl.value||'').trim()!==''){
   setTypeValue(form,'refund');
   syncTypeUi(form,{focusRef:false});
  }else if(getTypeValue(form)==='refund'){
   syncTypeUi(form,{focusRef:false});
  }
 });
}
})();
