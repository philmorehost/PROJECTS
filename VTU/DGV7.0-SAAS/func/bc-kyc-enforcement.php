<?php
if (!function_exists('bc_kyc_ensure_vendor_policy_column')) {
    function bc_kyc_ensure_vendor_policy_column($db, $vendor_id) {
        $columns = @mysqli_query($db, "SHOW COLUMNS FROM sas_vendors LIKE 'force_kyc'");
        if ($columns && mysqli_num_rows($columns) > 0) return true;
        if (!$columns) {
            $error = preg_replace('/[\r\n\t]+/', ' ', (string)mysqli_error($db));
            error_log('[DGV-KYC] schema autoheal failed reason=column_inspection_failed vendor_id='.(int)$vendor_id.' db_errno='.mysqli_errno($db).' db_error='.substr($error,0,1000));
            return false;
        }

        if (@mysqli_query($db, "ALTER TABLE sas_vendors ADD COLUMN force_kyc TINYINT(1) NOT NULL DEFAULT 0")) {
            error_log('[DGV-KYC] schema autoheal added sas_vendors.force_kyc vendor_id='.(int)$vendor_id);
            return true;
        }

        $alter_errno = mysqli_errno($db);
        $alter_error = preg_replace('/[\r\n\t]+/', ' ', (string)mysqli_error($db));
        if ($alter_errno === 1060) {
            $columns = @mysqli_query($db, "SHOW COLUMNS FROM sas_vendors LIKE 'force_kyc'");
            if ($columns && mysqli_num_rows($columns) > 0) {
                error_log('[DGV-KYC] schema autoheal observed concurrent sas_vendors.force_kyc addition vendor_id='.(int)$vendor_id);
                return true;
            }
        }
        error_log('[DGV-KYC] schema autoheal failed reason=column_add_failed vendor_id='.(int)$vendor_id.' db_errno='.$alter_errno.' db_error='.substr($alter_error,0,1000));
        return false;
    }
}

/** Fresh local policy read. Never establish authorization from session/option caches. */
function bc_kyc_enforcement_current($vendor_id){
    $vendor_id=(int)$vendor_id;
    if($vendor_id<=0){
        error_log('[DGV-KYC] policy lookup failed reason=invalid_vendor_id vendor_id='.$vendor_id);
        throw new RuntimeException('KYC policy is unavailable.');
    }

    global $connection_server;
    if(!($connection_server instanceof mysqli)){
        error_log('[DGV-KYC] policy lookup failed reason=database_connection_unavailable vendor_id='.$vendor_id);
        throw new RuntimeException('KYC policy is unavailable.');
    }

    $sql="SELECT v.force_kyc AS tenant_force,
        (SELECT MAX(CASE WHEN option_value='1' THEN 1 WHEN option_value='0' THEN 0 ELSE 2 END)
         FROM sas_super_admin_options WHERE option_name='force_kyc') AS platform_force
        FROM sas_vendors v WHERE v.id=? LIMIT 1";
    $stmt=mysqli_prepare($connection_server,$sql);
    if(!$stmt){
        $prepare_errno=mysqli_errno($connection_server);
        $error=preg_replace('/[\r\n\t]+/',' ',(string)mysqli_error($connection_server));
        if($prepare_errno===1054 && stripos($error,'force_kyc')!==false
            && bc_kyc_ensure_vendor_policy_column($connection_server,$vendor_id)) {
            $stmt=mysqli_prepare($connection_server,$sql);
            if(!$stmt){
                $prepare_errno=mysqli_errno($connection_server);
                $error=preg_replace('/[\r\n\t]+/',' ',(string)mysqli_error($connection_server));
            }
        }
        if(!$stmt){
            error_log('[DGV-KYC] policy lookup failed reason=prepare_failed vendor_id='.$vendor_id.' db_errno='.$prepare_errno.' db_error='.substr($error,0,1000));
            throw new RuntimeException('KYC policy is unavailable.');
        }
    }
    if(!mysqli_stmt_bind_param($stmt,'i',$vendor_id)){
        $error=preg_replace('/[\r\n\t]+/',' ',(string)mysqli_stmt_error($stmt));
        error_log('[DGV-KYC] policy lookup failed reason=bind_failed vendor_id='.$vendor_id.' db_errno='.mysqli_stmt_errno($stmt).' db_error='.substr($error,0,1000));
        mysqli_stmt_close($stmt);
        throw new RuntimeException('KYC policy is unavailable.');
    }
    if(!mysqli_stmt_execute($stmt)){
        $error=preg_replace('/[\r\n\t]+/',' ',(string)mysqli_stmt_error($stmt));
        error_log('[DGV-KYC] policy lookup failed reason=execute_failed vendor_id='.$vendor_id.' db_errno='.mysqli_stmt_errno($stmt).' db_error='.substr($error,0,1000));
        mysqli_stmt_close($stmt);
        throw new RuntimeException('KYC policy is unavailable.');
    }

    $tenant=null;
    $platform=null;
    if(!mysqli_stmt_bind_result($stmt,$tenant,$platform)){
        $error=preg_replace('/[\r\n\t]+/',' ',(string)mysqli_stmt_error($stmt));
        error_log('[DGV-KYC] policy lookup failed reason=result_bind_failed vendor_id='.$vendor_id.' db_errno='.mysqli_stmt_errno($stmt).' db_error='.substr($error,0,1000));
        mysqli_stmt_close($stmt);
        throw new RuntimeException('KYC policy is unavailable.');
    }
    $fetch_result=mysqli_stmt_fetch($stmt);
    if($fetch_result===false){
        $error=preg_replace('/[\r\n\t]+/',' ',(string)mysqli_stmt_error($stmt));
        error_log('[DGV-KYC] policy lookup failed reason=fetch_failed vendor_id='.$vendor_id.' db_errno='.mysqli_stmt_errno($stmt).' db_error='.substr($error,0,1000));
        mysqli_stmt_close($stmt);
        throw new RuntimeException('KYC policy is unavailable.');
    }
    mysqli_stmt_close($stmt);
    if($fetch_result===null){
        error_log('[DGV-KYC] policy lookup failed reason=vendor_row_not_found vendor_id='.$vendor_id);
        throw new RuntimeException('KYC policy is unavailable.');
    }

    $tenant=$tenant??'0';$platform=$platform??'0';
    if(!in_array((string)$tenant,['0','1'],true)||!in_array((string)$platform,['0','1'],true))throw new RuntimeException('KYC policy is invalid.');
    return (string)$tenant==='1'||(string)$platform==='1';
}
