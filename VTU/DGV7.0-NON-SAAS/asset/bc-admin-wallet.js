(function(){
if(window.bcAdminWalletLoaded && !window.__pkAdmSpaMounting)return;window.bcAdminWalletLoaded=true;
if(typeof document.removeEventListener==='function'){
 if(window.__bcAdminWalletClick)document.removeEventListener('click',window.__bcAdminWalletClick);
 if(window.__bcAdminWalletSubmit)document.removeEventListener('submit',window.__bcAdminWalletSubmit);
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
    if(form.elements.amount)form.elements.amount.value='';
    if(form.elements.original_reference)form.elements.original_reference.value='';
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
document.addEventListener('click',onClick);
document.addEventListener('submit',onSubmit);
})();
