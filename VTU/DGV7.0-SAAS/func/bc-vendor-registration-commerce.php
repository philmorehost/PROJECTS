<?php
/** Vendor signup invoices: integer minor units, immutable order snapshots and matched receipts. */
function bc_vreg_minor($value){
 if(!is_string($value)&&!is_int($value))throw new RuntimeException('Invalid configured price.');
 if(!preg_match('/\A(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?\z/D',(string)$value,$m))throw new RuntimeException('Invalid configured price.');
 return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
}
function bc_vreg_decimal($minor){return intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT);}
function bc_vreg_option_price($key){
 $r=bc_q_row('SELECT COUNT(*) AS n,MAX(option_value) AS value FROM sas_super_admin_options WHERE option_name=?',[$key]);
 if(!$r||(int)$r['n']!==1)throw new RuntimeException('Selected add-on has no configured price.');return bc_vreg_minor($r['value']);
}
function bc_vreg_quote($input,$server_domain_fee){
 $id=$input['billing_package_id']??'';if(!is_string($id)||!ctype_digit($id)||(int)$id<=0)throw new RuntimeException('Invalid plan.');
 $package=bc_q_row('SELECT id,price,duration_days FROM sas_billing_packages WHERE id=?',[(int)$id]);
 if(!$package||(int)$package['duration_days']<=0)throw new RuntimeException('Plan is unavailable.');
 $total=bc_vreg_minor($package['price']);if($total<=0)throw new RuntimeException('This plan has no valid positive registration price. Contact support.');
 $items=['package'=>$total];$flags=[];
 foreach(['apk'=>'apk_development_price','ios'=>'ios_development_price','playstore'=>'playstore_listing_price','sms_bridge'=>'sms_bridge_price'] as $name=>$key){$flags['order_'.$name]=isset($input['order_'.$name])?1:0;if($flags['order_'.$name]){$items[$name]=bc_vreg_option_price($key);$total+=$items[$name];}}
 $addons=$input['addons']??[];if(!is_array($addons)||count($addons)>50)throw new RuntimeException('Invalid add-ons.');$ids=[];
 foreach($addons as $addon){if(!is_string($addon)||!ctype_digit($addon)||(int)$addon<=0)throw new RuntimeException('Invalid add-on.');$ids[]=(int)$addon;}
 if(count(array_unique($ids))!==count($ids))throw new RuntimeException('Repeated add-on.');sort($ids);
 foreach($ids as $addon){$r=bc_q_row('SELECT id,price FROM sas_billing_addons WHERE id=?',[$addon]);if(!$r)throw new RuntimeException('Unknown add-on.');$items['addon_'.$addon]=bc_vreg_minor($r['price']);$total+=$items['addon_'.$addon];}
 $items['domain']=bc_vreg_minor($server_domain_fee);$total+=$items['domain'];
 if($total<=0||$total>9999999999)throw new RuntimeException('Registration total is invalid.');
 return ['version'=>1,'currency'=>'NGN','total'=>$total,'items'=>$items,'package_id'=>(int)$id,'duration_days'=>(int)$package['duration_days'],'flags'=>$flags,'addons'=>implode(',',$ids)];
}
function bc_vreg_invoice($row){
 $q=json_decode($row['price_snapshot']??'',true);
 if(!is_array($q)||($q['version']??0)!==1||($q['currency']??'')!=='NGN'||!is_int($q['total']??null)||$q['total']<=0||!is_array($q['items']??null))throw new RuntimeException('Untrusted or legacy invoice. Hold for review; do not approve.');
 $sum=0;foreach($q['items'] as $amount){if(!is_int($amount)||$amount<0)throw new RuntimeException('Invalid invoice.');$sum+=$amount;}
 if($sum!==$q['total']||($q['items']['package']??0)<=0||bc_vreg_minor($row['total_amount'])!==$q['total']||(int)$row['billing_package_id']!==$q['package_id']||($row['selected_addons']??'')!==$q['addons']||bc_vreg_minor($row['domain_registration_fee'])!==$q['items']['domain'])throw new RuntimeException('Invoice was changed. Hold for review.');
 foreach($q['flags'] as $name=>$flag)if((int)($row[$name]??0)!==$flag)throw new RuntimeException('Invoice options changed.');
 return $q;
}
function bc_vreg_ensure_commerce_schema(){
 global $connection_server;
 static $done_conns=[];
 if(!($connection_server instanceof mysqli))return;
 $cid=spl_object_id($connection_server);
 if(!empty($done_conns[$cid]))return;
 $done_conns[$cid]=true;
 @mysqli_query($connection_server,"CREATE TABLE IF NOT EXISTS sas_vendor_signup_receipts(reference VARCHAR(150) PRIMARY KEY,pending_id INT NOT NULL UNIQUE) ENGINE=InnoDB");
 $pv_tbl=@mysqli_query($connection_server,"SHOW TABLES LIKE 'sas_pending_vendors'");
 if($pv_tbl&&mysqli_num_rows($pv_tbl)>0){
  $pv_cols=[];
  $q=@mysqli_query($connection_server,"SHOW COLUMNS FROM sas_pending_vendors");
  if($q){while($c=mysqli_fetch_assoc($q))$pv_cols[strtolower((string)$c['Field'])]=true;}
  $pv_ddl=[
   'payment_status'=>"ALTER TABLE sas_pending_vendors ADD COLUMN payment_status VARCHAR(50) NOT NULL DEFAULT 'pending'",
   'paystack_reference'=>"ALTER TABLE sas_pending_vendors ADD COLUMN paystack_reference VARCHAR(255) NULL",
   'price_snapshot'=>"ALTER TABLE sas_pending_vendors ADD COLUMN price_snapshot TEXT NULL",
   'payment_evidence'=>"ALTER TABLE sas_pending_vendors ADD COLUMN payment_evidence TEXT NULL",
   'email_verified_at'=>"ALTER TABLE sas_pending_vendors ADD COLUMN email_verified_at DATETIME NULL",
   'business_name'=>"ALTER TABLE sas_pending_vendors ADD COLUMN business_name VARCHAR(190) DEFAULT NULL",
   'business_registration_no'=>"ALTER TABLE sas_pending_vendors ADD COLUMN business_registration_no VARCHAR(100) DEFAULT NULL",
   'compliance_review'=>"ALTER TABLE sas_pending_vendors ADD COLUMN compliance_review TEXT NULL",
   'selected_addons'=>"ALTER TABLE sas_pending_vendors ADD COLUMN selected_addons TEXT NULL",
   'domain_registration_fee'=>"ALTER TABLE sas_pending_vendors ADD COLUMN domain_registration_fee DECIMAL(10,2) DEFAULT 0",
   'total_amount'=>"ALTER TABLE sas_pending_vendors ADD COLUMN total_amount DECIMAL(10,2) DEFAULT 0",
  ];
  foreach($pv_ddl as $col=>$sql){if(empty($pv_cols[$col]))@mysqli_query($connection_server,$sql);}
 }
 $v_tbl=@mysqli_query($connection_server,"SHOW TABLES LIKE 'sas_vendors'");
 if($v_tbl&&mysqli_num_rows($v_tbl)>0){
  $v_cols=[];
  $q=@mysqli_query($connection_server,"SHOW COLUMNS FROM sas_vendors");
  if($q){while($c=mysqli_fetch_assoc($q))$v_cols[strtolower((string)$c['Field'])]=true;}
  $v_ddl=[
   'email_verified_at'=>"ALTER TABLE sas_vendors ADD COLUMN email_verified_at DATETIME NULL",
   'onboarding_compliance_review'=>"ALTER TABLE sas_vendors ADD COLUMN onboarding_compliance_review TEXT NULL",
   'kyc_status'=>"ALTER TABLE sas_vendors ADD COLUMN kyc_status INT DEFAULT 0",
   'access_hash'=>"ALTER TABLE sas_vendors ADD COLUMN access_hash VARCHAR(100) UNIQUE DEFAULT NULL",
   'app_base_url'=>"ALTER TABLE sas_vendors ADD COLUMN app_base_url VARCHAR(255) DEFAULT NULL",
   'apk_ordered'=>"ALTER TABLE sas_vendors ADD COLUMN apk_ordered TINYINT(1) DEFAULT 0",
   'ios_ordered'=>"ALTER TABLE sas_vendors ADD COLUMN ios_ordered TINYINT(1) DEFAULT 0",
   'playstore_ordered'=>"ALTER TABLE sas_vendors ADD COLUMN playstore_ordered TINYINT(1) DEFAULT 0",
   'sms_bridge_ordered'=>"ALTER TABLE sas_vendors ADD COLUMN sms_bridge_ordered TINYINT(1) DEFAULT 0",
   'selected_addons'=>"ALTER TABLE sas_vendors ADD COLUMN selected_addons TEXT DEFAULT NULL",
  ];
  foreach($v_ddl as $col=>$sql){if(empty($v_cols[$col]))@mysqli_query($connection_server,$sql);}
 }
}
function bc_vreg_receipt_matches($row){
 try{$quote=bc_vreg_invoice($row);$p=json_decode($row['payment_evidence']??'',true);
 return strtolower(trim((string)($row['payment_status']??'')))==='paid'&&is_array($p)&&($p['amount']??null)===$quote['total']&&($p['currency']??'')==='NGN'&&($p['method']??'')===$row['payment_method']&&hash_equals(hash('sha256',$row['price_snapshot']),(string)($p['invoice_hash']??''))&&!empty($p['reference'])&&!empty($p['verified_at']);
 }catch(Throwable $e){return false;}
}
function bc_vreg_online_receipt($data,$requested_reference){
 global $connection_server;
 if(!is_array($data)||($data['status']??'')!=='success'||!is_string($data['reference']??null)||!hash_equals($requested_reference,$data['reference']))return false;
 bc_vreg_ensure_commerce_schema();
 $connection_server->begin_transaction();try{
  $row=bc_q_row('SELECT * FROM sas_pending_vendors WHERE paystack_reference=? FOR UPDATE',[$requested_reference]);
  $cur_pay_status=strtolower(trim((string)($row['payment_status']??'')));
  if(!$row||$row['payment_method']!=='paystack'||!in_array($cur_pay_status,['pending','unpaid','','paid'],true))throw new RuntimeException('Unknown registration payment.');
  $q=bc_vreg_invoice($row);
  if(($data['currency']??'')!=='NGN'||!is_int($data['amount']??null)||$data['amount']!==$q['total']||strtolower(trim((string)($data['customer']['email']??'')))!==strtolower(trim((string)$row['email']))||(string)($data['metadata']['pending_vendor_id']??'')!==(string)$row['id']||($data['metadata']['type']??'')!=='vendor_subscription')throw new RuntimeException('Payment mismatch.');
  if($cur_pay_status==='paid'){
   if(bc_vreg_receipt_matches($row)){$connection_server->commit();return true;}
   if(!empty($row['payment_evidence']))throw new RuntimeException('Untrusted payment state.');
  }
  $p=['method'=>'paystack','amount'=>$q['total'],'currency'=>'NGN','invoice_hash'=>hash('sha256',$row['price_snapshot']),'reference'=>$requested_reference,'verified_at'=>gmdate('c')];
  $existing_for_pending=bc_q_row('SELECT reference FROM sas_vendor_signup_receipts WHERE pending_id=? LIMIT 1',[(int)$row['id']]);
  if($existing_for_pending){
   $conflict=bc_q_row('SELECT pending_id FROM sas_vendor_signup_receipts WHERE reference=? AND pending_id<>? LIMIT 1',[$requested_reference,(int)$row['id']]);
   if($conflict)throw new RuntimeException('Receipt reference already claimed.');
   if(bc_q('UPDATE sas_vendor_signup_receipts SET reference=? WHERE pending_id=?',[$requested_reference,(int)$row['id']])!==true)throw new RuntimeException('Payment record unavailable.');
  }else{
   if(bc_q('INSERT INTO sas_vendor_signup_receipts(reference,pending_id) VALUES(?,?)',[$requested_reference,(int)$row['id']])!==true)throw new RuntimeException('Payment record unavailable.');
  }
  if(bc_q("UPDATE sas_pending_vendors SET payment_status='paid',payment_evidence=? WHERE id=?",[json_encode($p,JSON_THROW_ON_ERROR),(int)$row['id']])!==true)throw new RuntimeException('Payment record unavailable.');
  $connection_server->commit();return true;
 }catch(Throwable $e){$connection_server->rollback();return false;}
}
function bc_vreg_manual_receipt($id,$actor,$input){
 global $connection_server;
 $verified=$GLOBALS['bc_vreg_verified_payment_actor']??[];unset($GLOBALS['bc_vreg_verified_payment_actor']);
 if((int)($verified['actor']??0)!==(int)($actor['id']??0)||(int)($verified['pending']??0)!==(int)$id)throw new RuntimeException('Verified platform-owner action required.');
 $policy=bc_vreg_policy();if(($policy['payment_mode']??'online')!=='both')throw new RuntimeException('Manual registration deposits are disabled. Enable "Online and manual bank deposit" in Vendor Registration Security first.');
 bc_security_ensure_schema();
 bc_vreg_ensure_commerce_schema();
 $connection_server->begin_transaction();try{
  $row=bc_q_row('SELECT * FROM sas_pending_vendors WHERE id=? FOR UPDATE',[(int)$id]);
  $cur_pay_status=strtolower(trim((string)($row['payment_status']??'')));
  if(!$row||(int)($row['status']??-1)!==0||$row['payment_method']!=='bank_deposit'||$cur_pay_status==='paid')throw new RuntimeException('Invalid manual payment action.');
  $q=bc_vreg_invoice($row);
  $reference=trim((string)($input['deposit_reference']??''));
  $raw_amount=trim((string)($input['deposit_amount']??''));
  if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._:\/-]{5,99}\z/D',$reference)||bc_vreg_minor($raw_amount)!==$q['total']||($input['deposit_confirmed']??'')!=='1')throw new RuntimeException('Confirm the exact NGN amount ('.bc_vreg_decimal($q['total']).') and bank statement reference (min 6 characters), and tick the verification checkbox.');
  $p=['method'=>'bank_deposit','amount'=>$q['total'],'currency'=>'NGN','invoice_hash'=>hash('sha256',$row['price_snapshot']),'reference'=>$reference,'reviewer'=>(int)$actor['id'],'verified_at'=>gmdate('c')];
  $ref_key='bank:'.strtolower($reference);
  $existing_for_pending=bc_q_row('SELECT reference FROM sas_vendor_signup_receipts WHERE pending_id=? LIMIT 1',[(int)$id]);
  if($existing_for_pending){
   $conflict=bc_q_row('SELECT pending_id FROM sas_vendor_signup_receipts WHERE reference=? AND pending_id<>? LIMIT 1',[$ref_key,(int)$id]);
   if($conflict)throw new RuntimeException('That bank statement reference has already been used for another registration.');
   if(bc_q('UPDATE sas_vendor_signup_receipts SET reference=? WHERE pending_id=?',[$ref_key,(int)$id])!==true)throw new RuntimeException('Payment record unavailable.');
  }else{
   if(bc_q('INSERT INTO sas_vendor_signup_receipts(reference,pending_id) VALUES(?,?)',[$ref_key,(int)$id])!==true)throw new RuntimeException('Payment record unavailable (duplicate bank statement reference or receipts table error).');
  }
  if(!bc_sec_audit(0,'spadmin',(string)$actor['id'],'vendor_manual_payment','pending#'.(int)$id,'NGN '.bc_vreg_decimal($q['total']).'; reference='.$reference)||bc_q("UPDATE sas_pending_vendors SET payment_status='paid',payment_evidence=? WHERE id=?",[json_encode($p,JSON_THROW_ON_ERROR),(int)$id])!==true)throw new RuntimeException('Payment record unavailable.');
  $connection_server->commit();
 }catch(Throwable $e){$connection_server->rollback();throw $e;}
}
function bc_vreg_device(){
 $value=$_COOKIE['bc_vendor_device']??null;
 if(!is_string($value)||!preg_match('/\A[a-f0-9]{64}\z/D',$value)){$value=bin2hex(random_bytes(32));setcookie('bc_vendor_device',$value,['expires'=>time()+31536000,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);$_COOKIE['bc_vendor_device']=$value;}
 return hash('sha256',$value);
}
/** Called inside the pending-application INSERT transaction. All keys are locked in stable order. */
function bc_vreg_daily_claim($email,$phone,$device){
 $keys=[hash('sha256','email:'.strtolower($email)),hash('sha256','phone:'.$phone),hash('sha256','device:'.$device)];sort($keys);
 foreach($keys as $key){if(bc_q('INSERT IGNORE INTO sas_vendor_signup_daily(identity_hash,until_at) VALUES(?,NOW())',[$key])!==true)throw new RuntimeException('Signup limits unavailable.');$row=bc_q_row('SELECT until_at>NOW() AS busy FROM sas_vendor_signup_daily WHERE identity_hash=? FOR UPDATE',[$key]);if(!$row||!empty($row['busy']))throw new RuntimeException('Only one website application per email, phone and browser is allowed in 24 hours.');if(bc_q('UPDATE sas_vendor_signup_daily SET until_at=DATE_ADD(NOW(),INTERVAL 24 HOUR) WHERE identity_hash=?',[$key])!==true)throw new RuntimeException('Signup limits unavailable.');}
}
function bc_vreg_verified_mailbox($policy){
 $token=$_SESSION['vreg_verified_token']??'';if(!is_string($token))return null;
 $row=bc_q_row('SELECT *,expires_at>NOW() AS fresh FROM sas_vendor_signup_challenges WHERE token=?',[$token]);
 return $row&&!empty($row['fresh'])&&$row['consumed_at']!==null&&$row['application_used_at']===null&&hash_equals($row['binding'],bc_vreg_binding())&&hash_equals($row['epoch'],$policy['epoch'])?$row:null;
}
function bc_vreg_phone($phone){
 if(!is_string($phone))return '';
 $digits=preg_replace('/\A(?:\+234|234|0)/','',$phone);
 // Nigerian mobile numbering validation is not proof of SIM ownership or WhatsApp availability.
 if(strpos($phone,'+')===0&&strpos($phone,'+234')!==0)return preg_match('/\A\+[1-9][0-9]{7,14}\z/D',$phone)&&!preg_match('/([0-9])\1{6}\z/',$phone)?$phone:'';
 if(!preg_match('/\A(?:70[1-9]|80[2-9]|81[0-9]|90[1-9]|91[1-6])[0-9]{7}\z/D',$digits))return '';
 if(preg_match('/([0-9])\1{6}\z/D',$digits))return '';
 return '+234'.$digits;
}

function bc_vreg_existing_domain($domain,$dns=null){
 if(!is_string($domain)||strlen($domain)>253||!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/D',$domain)||preg_match('/\.(?:test|invalid|example|localhost|local|internal)\z/D',$domain))return false;
 $token=$_SESSION['vreg_domain_token']??'';if(!is_string($token)||strlen($token)!==64)return false;
 $records=$dns?$dns('_vendor-verification.'.$domain):@dns_get_record('_vendor-verification.'.$domain,DNS_TXT);
 foreach(is_array($records)?$records:[] as $record)if(is_string($record['txt']??null)&&hash_equals('vendor-verify='.$token,$record['txt']))return true;
 return false;
}
function bc_vreg_insert_application($sql,$email,$phone,$device,$policy){
 global $connection_server;
 try{
  $verified=bc_vreg_verified_mailbox($policy);if(!$verified||!hash_equals($verified['email'],$email))return false;
  $engine=bc_q_row("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sas_pending_vendors'");if(strtolower($engine['ENGINE']??'')!=='innodb')return false;
  $connection_server->begin_transaction();
  bc_vreg_daily_claim($email,$phone,$device);
  $affected=0;
  if(bc_q('UPDATE sas_vendor_signup_challenges SET application_used_at=NOW() WHERE token=? AND application_used_at IS NULL AND consumed_at IS NOT NULL AND expires_at>NOW()',[$verified['token']],$affected)!==true||$affected!==1)throw new RuntimeException('Mailbox proof expired or used.');
  if(mysqli_query($connection_server,$sql)!==true)throw new RuntimeException('Application could not be recorded.');
  $id=(int)mysqli_insert_id($connection_server);$connection_server->commit();unset($_SESSION['vreg_verified_token']);return $id;
 }catch(Throwable $e){$connection_server->rollback();error_log('[VendorReg] Application refused: '.$e->getMessage());return false;}
}
