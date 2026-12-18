<?php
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
        $error=preg_replace('/[\r\n\t]+/',' ',(string)mysqli_error($connection_server));
        error_log('[DGV-KYC] policy lookup failed reason=prepare_failed vendor_id='.$vendor_id.' db_errno='.mysqli_errno($connection_server).' db_error='.substr($error,0,1000));
        throw new RuntimeException('KYC policy is unavailable.');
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
