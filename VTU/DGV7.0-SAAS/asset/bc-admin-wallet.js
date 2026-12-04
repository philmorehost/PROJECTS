(function(){
if(window.bcAdminWalletLoaded && !window.__pkAdmSpaMounting)return;window.bcAdminWalletLoaded=true;
if(typeof document.removeEventListener==='function'){
 if(window.__bcAdminWalletClick)document.removeEventListener('click',window.__bcAdminWalletClick);
 if(window.__bcAdminWalletSubmit)document.removeEventListener('submit',window.__bcAdminWalletSubmit);
}
/* Inline privileged actions: OTP requests carry only CSRF and purpose. */
const onClick=async function(event) {
 const button=event.target.closest('[data-security-send]');if(!button||button.disabled)return;
 const form=button.closest('form'),status=form.querySelector('[data-wallet-status]');
 const data=new FormData();data.set('_csrf_token',form.elements._csrf_token.value);data.set(button.dataset.securitySend,'1');
 button.disabled=true;const label=button.textContent;status.textContent='Sending…';
 try{
  const response=await fetch(form.action||location.href,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});
  const json=await response.json();status.textContent=json.message||'Could not send code.';
  button.textContent=json.status==='success'?'SENT':label;
  if(json.status==='success' && form.elements.factor_method)form.elements.factor_method.value='email';
 }catch(error){button.textContent=label;status.textContent='Could not send code. Try again.';}finally{button.disabled=false;}
};
const onSubmit=async function(event){
 const form=event.target;if(!form.matches('[data-admin-wallet],[data-channel-policy],[data-bc-settings-unlock]'))return;
 event.preventDefault();if(form.dataset.busy==='1')return;
 const button=event.submitter||(typeof form.querySelector==='function'?form.querySelector('button[type="submit"],button:not([type]),input[type="submit"]'):null);
 if(!button)return;
 const status=form.querySelector('[data-wallet-status]'),data=new FormData(form);
 if(button.name)data.set(button.name,button.value||'1');
 const isSettingsUnlock=!!((typeof form.hasAttribute==='function'&&form.hasAttribute('data-bc-settings-unlock'))||button.name==='gauth-unlock');
 form.dataset.busy='1';button.disabled=true;if(status)status.textContent='Verifying and saving…';
 try{
  const response=await fetch(form.action||location.href,{method:'POST',body:data,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}});
  const contentType=(response.headers&&typeof response.headers.get==='function')?(response.headers.get('content-type')||''):'';
  if(response.redirected&&contentType.indexOf('application/json')===-1){
   if(isSettingsUnlock && typeof window.location.assign==='function'){window.location.assign(response.url||window.location.href);}
   return;
  }
  const json=await response.json();
  if(status)status.textContent=json.message||'Could not confirm result. Check history before retrying.';
  if(json.status==='success'){
   for(const input of form.querySelectorAll('input[type=password],input[name=otp_code]'))input.value='';
   button.dataset.complete='1';
   if(json.reload||isSettingsUnlock){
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
   button.textContent='Saved — refresh before another action';
  }
 }catch(error){if(status)status.textContent='Result uncertain. Check transaction history before retrying; do not start a new request blindly.';}
 finally{
  form.dataset.busy='0';
  button.disabled=button.dataset.complete==='1';
  if(typeof window.bcUnlockForm==='function')window.bcUnlockForm(form);
 }
};
window.__bcAdminWalletClick=onClick;
window.__bcAdminWalletSubmit=onSubmit;
document.addEventListener('click',onClick);
document.addEventListener('submit',onSubmit);
})();
