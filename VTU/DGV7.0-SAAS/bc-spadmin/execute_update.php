<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

// execute_update.php

// Buffer ALL output immediately — bc-spadmin-config.php is a full page router
// that may emit headers/HTML before we can output JSON.
ob_start();
ini_set('display_errors', 0);
error_reporting(0);

bc_secure_session_start();
if (!isset($_SESSION["spadmin_session"])) {
    ob_end_clean();
    http_response_code(403);
    die(json_encode(['status' => 'error', 'message' => 'Unauthorized Access']));
}

// Prevent timeout on slow networks
set_time_limit(0);
ini_set('memory_limit', '512M');

require_once("../func/bc-spadmin-config.php");
// Discard any HTML/redirect output from the config include
ob_clean();

define('ROOT_DIR', dirname(__DIR__)); // SAAS root directory
define('TEMP_DIR', ROOT_DIR . '/tmp_update');
define('BACKUP_DIR', ROOT_DIR . '/backups');
define('ZIP_FILE', TEMP_DIR . '/update.zip');
define('STAGING_DIR', TEMP_DIR . '/staging');

// Edition guard: refuse a package built for the other edition BEFORE any file is
// deleted or overwritten. The check-update request now carries this installation's
// edition, but a mis-mapped license record on the manager can still hand back the
// wrong zip; applying it would overwrite this edition's files with the other's.
function bc_update_edition_of($declared) {
    $d = strtolower((string)$declared);
    if ($d === '') return '';
    if (strpos($d, 'non') !== false || strpos($d, 'standalone') !== false || strpos($d, 'standard') !== false) return 'NON-SAAS';
    if (strpos($d, 'saas') !== false) return 'SAAS';
    return '';
}
function bc_assert_update_edition($manifest, $staging_dir_actual, $expected) {
    $declared = '';
    foreach (array('edition', 'tier', 'product', 'project', 'channel', 'package') as $key) {
        if (!empty($manifest[$key]) && is_string($manifest[$key])) { $declared = $manifest[$key]; break; }
    }
    $declared_edition = bc_update_edition_of($declared);
    if ($declared_edition !== '' && $declared_edition !== $expected) {
        throw new Exception("Wrong update package: this is a $expected installation but the package is for $declared_edition. No files were changed. Ask the provider to map your license to the $expected package.");
    }
    $files_dir = $staging_dir_actual . '/files';
    if (is_dir($files_dir . '/func')) {
        $saas_marker = file_exists($files_dir . '/func/bc-levelup.php') || file_exists($files_dir . '/func/bc-spadmin-config.php');
        $nonsaas_marker = file_exists($files_dir . '/func/bc-integrity.php');
        if ($expected === 'SAAS' && $nonsaas_marker && !$saas_marker) {
            throw new Exception("Wrong update package: the package contains NON-SAAS files (func/bc-integrity.php) but this is a SAAS installation. No files were changed.");
        }
        if ($expected === 'NON-SAAS' && $saas_marker && !$nonsaas_marker) {
            throw new Exception("Wrong update package: the package contains SAAS files (func/bc-levelup.php) but this is a NON-SAAS installation. No files were changed.");
        }
    }
}


// Grab backup filenames from POST
$backup_zip = $_POST['backup_zip'] ?? null;
$backup_sql = $_POST['backup_sql'] ?? null;

function bc_is_protected_runtime_path($rel) {
    $norm = strtolower(ltrim(str_replace('\\', '/', (string)$rel), '/'));
    if ($norm === '') return false;
    $exact = [
        'func/db-json.php',
        'func/bc-activation.php',
        'func/levelup.php',
        'func/.license.lock',
        'installed.lock',
    ];
    if (in_array($norm, $exact, true)) return true;
    $prefixes = ['func/cache/', 'backups/', 'tmp_update/'];
    foreach ($prefixes as $prefix) {
        if ($norm === rtrim($prefix, '/') || strpos($norm, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

// Helper functions for directory copy and clean up
function recursive_move($src, $dst, $rel_prefix = '') {
    if (!is_dir($src)) return;
    $dir = opendir($src);
    @mkdir($dst, 0755, true);
    while (false !== ($file = readdir($dir))) {
        if (($file !== '.') && ($file !== '..')) {
            $rel = ltrim($rel_prefix . '/' . $file, '/');
            if (bc_is_protected_runtime_path($rel)) {
                continue;
            }
            if (is_dir($src . '/' . $file)) {
                recursive_move($src . '/' . $file, $dst . '/' . $file, $rel);
            } else {
                // Ensure target is removed before rename for Windows compatibility
                if (file_exists($dst . '/' . $file)) {
                    @unlink($dst . '/' . $file);
                }
                rename($src . '/' . $file, $dst . '/' . $file);
            }
        }
    }
    closedir($dir);
    @rmdir($src); // Clean up empty directories as we go
}

function cleanup_temp_files() {
    $dir = TEMP_DIR;
    if (!is_dir($dir)) return;
    
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($files as $fileinfo) {
        $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
        @$todo($fileinfo->getRealPath());
    }
    @rmdir($dir);
}

// Rollback function
function restore_backup($zip_filename, $sql_filename, $connection_server) {
    if (!$zip_filename || !$sql_filename) {
        return "Backup filenames missing.";
    }

    $zip_path = BACKUP_DIR . '/' . $zip_filename;
    $sql_path = BACKUP_DIR . '/' . $sql_filename;

    // 1. Restore Files
    if (file_exists($zip_path)) {
        $zip = new ZipArchive;
        if ($zip->open($zip_path) === TRUE) {
            $zip->extractTo(ROOT_DIR);
            $zip->close();
        } else {
            return "Could not open or extract file backup ZIP archive.";
        }
    } else {
        return "File backup ZIP archive not found.";
    }

    // 2. Restore Database
    if (file_exists($sql_path)) {
        $sql_contents = file_get_contents($sql_path);
        if (!$connection_server) {
            return "Database connection is not available during restore.";
        }
        
        // Execute restore SQL script using multi_query
        if (mysqli_multi_query($connection_server, $sql_contents)) {
            // Flush multi-query buffers
            do {
                if ($res = mysqli_store_result($connection_server)) {
                    mysqli_free_result($res);
                }
            } while (mysqli_more_results($connection_server) && mysqli_next_result($connection_server));
        } else {
            return "Database restore query failed: " . mysqli_error($connection_server);
        }
    } else {
        return "Database backup SQL file not found.";
    }

    return true;
}

try {
    // ---------------------------------------------------------
    // 1. EXTRACT UPDATE ZIP TO STAGING
    // ---------------------------------------------------------
    if (!file_exists(ZIP_FILE)) {
        throw new Exception("Downloaded update package does not exist.");
    }

    $zip = new ZipArchive;
    if ($zip->open(ZIP_FILE) === TRUE) {
        // Write ZIP contents to a log file for debugging
        $zip_files_log = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $zip_files_log[] = $zip->getNameIndex($i);
        }
        file_put_contents('zip_contents.log', implode("\n", $zip_files_log));

        if (is_dir(STAGING_DIR)) {
            remove_directory(STAGING_DIR);
        }
        mkdir(STAGING_DIR, 0755, true);
        $zip->extractTo(STAGING_DIR);
        $zip->close();
    } else {
        throw new Exception("Failed to open or extract the update ZIP file.");
    }

    $staging_dir_actual = STAGING_DIR;
    $manifest_path = STAGING_DIR . '/manifest.json';
    if (!file_exists($manifest_path)) {
        // Look for manifest.json in immediate subdirectories (e.g. if the folder was zipped instead of its contents)
        $subdirs = glob(STAGING_DIR . '/*', GLOB_ONLYDIR);
        $found = false;
        if (!empty($subdirs)) {
            foreach ($subdirs as $subdir) {
                if (file_exists($subdir . '/manifest.json')) {
                    $staging_dir_actual = $subdir;
                    $manifest_path = $subdir . '/manifest.json';
                    $found = true;
                    break;
                }
            }
        }
        if (!$found) {
            throw new Exception("Update manifest file (manifest.json) is missing from the package.");
        }
    }
    
    $manifest = json_decode(file_get_contents($manifest_path), true);
    if (!$manifest || !isset($manifest['version'])) {
        throw new Exception("Manifest file is corrupted or version is not specified.");
    }

    bc_assert_update_edition($manifest, $staging_dir_actual, 'SAAS');
    require_once __DIR__ . '/../func/bc-update-manifest-guard.php';
    bc_update_validate_manifest_staging($manifest, $staging_dir_actual);

    // ---------------------------------------------------------
    // 2. DELETE OLD FILES (GitHub effect)
    // ---------------------------------------------------------
    if (!empty($manifest['files_to_delete'])) {
        foreach ($manifest['files_to_delete'] as $file) {
            // Directory Traversal Prevention: Clean paths to contain only allowed sub-files
            $clean_path = str_replace(['../', '..\\'], '', $file);
            if (bc_is_protected_runtime_path($clean_path)) {
                continue;
            }
            $target_file = ROOT_DIR . '/' . ltrim($clean_path, '/\\');
            if (file_exists($target_file) && is_file($target_file)) {
                @unlink($target_file);
            }
        }
    }

    // ---------------------------------------------------------
    // 3. COPY NEW FILES TO LIVE ROOT
    // ---------------------------------------------------------
    $source_files = $staging_dir_actual . '/files';
    if (is_dir($source_files)) {
        recursive_move($source_files, ROOT_DIR);
    } else {
        // Fallback: If no "files" folder exists, assume the staging directory itself contains the update files.
        // We must exclude the manifest and other update metadata.
        $dir = opendir($staging_dir_actual);
        while (false !== ($file = readdir($dir))) {
            if ($file !== '.' && $file !== '..' && $file !== 'manifest.json' && $file !== 'update.sql') {
                if (bc_is_protected_runtime_path($file)) {
                    continue;
                }
                $src_path = $staging_dir_actual . '/' . $file;
                $dst_path = ROOT_DIR . '/' . $file;
                if (is_dir($src_path)) {
                    recursive_move($src_path, $dst_path, $file);
                } else {
                    if (file_exists($dst_path)) @unlink($dst_path);
                    rename($src_path, $dst_path);
                }
            }
        }
        closedir($dir);
    }

    // Ensure the live activation file stays synced with the authoritative DB license_key
    if ($connection_server && function_exists('bc_write_activation')) {
        $q_lic = @mysqli_query($connection_server, "SELECT option_value FROM sas_super_admin_options WHERE option_name='license_key' LIMIT 1");
        if ($q_lic && ($r_lic = mysqli_fetch_assoc($q_lic)) && !empty($r_lic['option_value'])) {
            @bc_write_activation(trim((string)$r_lic['option_value']));
        }
    }

    // ---------------------------------------------------------
    // 4. DATABASE MIGRATIONS
    // ---------------------------------------------------------
    if (!empty($manifest['database_queries'])) {
        if (!$connection_server) {
            throw new Exception("Database connection is not available for running migrations.");
        }
        foreach ($manifest['database_queries'] as $query) {
            if (empty(trim($query))) continue;
            
            // Execute table modifications with error suppression for pre-existing items
            try {
                $q_res = mysqli_query($connection_server, $query);
                if (!$q_res) {
                    $err_msg = mysqli_error($connection_server);
                    // Ignore safe errors (such as pre-existing columns or tables)
                    $ignore_error = false;
                    $safe_patterns = [
                        'duplicate column name',
                        'already exists',
                        'duplicate key name',
                        'multiple primary keys'
                    ];
                    foreach ($safe_patterns as $pattern) {
                        if (stripos($err_msg, $pattern) !== false) {
                            $ignore_error = true;
                            break;
                        }
                    }
                    if (!$ignore_error) {
                        throw new Exception("Migration query failed: {$query}. Error: {$err_msg}");
                    }
                }
            } catch (Exception $db_ex) {
                // If it is a real failure, bubble up
                throw new Exception($db_ex->getMessage());
            }
        }
    }

    // ---------------------------------------------------------
    // 5. VERIFY ENGINE & UPDATE SYSTEM SETTINGS (VERSION)
    // ---------------------------------------------------------
    if ($connection_server) {
        require_once ROOT_DIR . '/func/bc-schema-autoheal.php';
        $autoheal = bc_schema_autoheal($connection_server);
        if (empty($autoheal['ok'])) {
            throw new Exception('Automated schema migration failed: ' . ($autoheal['error'] ?? ($autoheal['code'] ?? 'unknown')));
        }
        bc_update_verify_required_innodb($connection_server, $manifest, ROOT_DIR);
    }
    $new_version = trim($manifest['version']);
    
    // Save version inside options table via prepared statement
    $vStmt = mysqli_prepare($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('system_version', ?) ON DUPLICATE KEY UPDATE option_value = ?");
    if ($vStmt) {
        mysqli_stmt_bind_param($vStmt, 'ss', $new_version, $new_version);
        mysqli_stmt_execute($vStmt);
        mysqli_stmt_close($vStmt);
    }

    // Clean up temporary files on success & prune old backups beyond 2 sets
    cleanup_temp_files();
    require_once ROOT_DIR . '/func/bc-backup-prune.php';
    $pruned_backups = bc_prune_old_backups(BACKUP_DIR, 2, 14, array_filter([(string)$backup_zip, (string)$backup_sql]));

    ob_end_clean();
    echo json_encode([
        'status' => 'success',
        'message' => 'System successfully updated to version ' . $new_version,
        'pruned_backups' => $pruned_backups
    ]);
    exit;

} catch (Exception $e) {
    // ---------------------------------------------------------
    // CRITICAL EXCEPTION: EXECUTE ROLLBACK
    // ---------------------------------------------------------
    $error_msg = $e->getMessage();
    $has_backup = (!empty($backup_zip) || !empty($backup_sql));
    $rollback_status = $has_backup ? restore_backup($backup_zip, $backup_sql, $connection_server) : null;
    
    cleanup_temp_files();

    ob_end_clean();
    if (!$has_backup) {
        echo json_encode([
            'status' => 'error',
            'message' => "Update failed: {$error_msg}.<br><b>Note:</b> Automated rollback was skipped because pre-update backup was disabled for this run. If needed, restore from an earlier snapshot in '/backups' or re-run the update."
        ]);
    } elseif ($rollback_status === true) {
        echo json_encode([
            'status' => 'error',
            'message' => "Update failed: {$error_msg}.<br><b>Your system files and database have been successfully restored to their pre-update state.</b>"
        ]);
    } else {
        echo json_encode([
            'status' => 'error',
            'message' => "Update failed: {$error_msg}.<br><b>CRITICAL WARNING:</b> Automated rollback failed ({$rollback_status}). Please restore your files and database manually using the backups in the '/backups' directory."
        ]);
    }
    exit;
}

// Helper to remove directory recursively (used for staging cleanup)
function remove_directory($dir) {
    if (!is_dir($dir)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $fileinfo) {
        $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
        @$todo($fileinfo->getRealPath());
    }
    @rmdir($dir);
}
