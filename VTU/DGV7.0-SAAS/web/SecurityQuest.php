<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-config.php");
    if(!bc_security_question_policy((int)$get_logged_user_details["vendor_id"])["web"]){header("Location: Dashboard.php");exit;}
    if($_SERVER["REQUEST_METHOD"]==="POST")bc_validate_csrf();
        
    if(isset($_POST["set-answer"])){
        $quest = trim(strip_tags((string)($_POST["quest"] ?? '')));
        $answer = trim(strip_tags(strtolower((string)($_POST["answer"] ?? ''))));
        if(!empty($quest) && is_numeric($quest) && !empty($answer)){
            if((strlen($answer) >= 3) && (strlen($answer) <= 20)){
                $cur_quest = trim((string)($get_logged_user_details["security_quest"] ?? ''));
                $cur_ans = trim((string)($get_logged_user_details["security_answer"] ?? ''));
                if(empty($cur_quest) || empty($cur_ans) || (strlen($cur_ans) < 3) || (strlen($cur_ans) > 20)){
                    alterUser($get_logged_user_details["username"], "security_quest", $quest);
                    alterUser($get_logged_user_details["username"], "security_answer", $answer);
                    unset($_SESSION['_security_answer_hash'], $_SESSION['bc_security_quest_verified_vid'], $_SESSION['bc_security_quest_verified_user']);
                    //Security Details Sets Successfully, Proceed To Answer Security Questions
                    $json_response_array = array("desc" => "Security Details Sets Successfully, Proceed To Answer Security Questions");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    //Security Details Cannot Be Changed, Click On Recovery Button To Alter Details
                    $json_response_array = array("desc" => "Security Details Cannot Be Changed, Click On Recovery Button To Alter Details");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                //Security Answer Must Be Between 3-20 Charaters Without Special Charaters
                $json_response_array = array("desc" => "Security Answer Must Be Between 3-20 Charaters Without Special Charaters");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            //Security Answer Cannot Be Empty
            $json_response_array = array("desc" => "Security Answer Cannot Be Empty");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["submit-answer"])){
        $answer = trim(strip_tags(strtolower((string)($_POST["answer"] ?? ''))));
        $db_ans = trim(strtolower((string)($get_logged_user_details["security_answer"] ?? '')));
        if(!empty($answer)){
            if((strlen($answer) >= 3) && (strlen($answer) <= 20)){
                if($db_ans !== '' && hash_equals($db_ans, $answer)){
                    setcookie("security_answer", $db_ans, time() + (6 * 60 * 60), "/");
                    $_COOKIE["security_answer"] = $db_ans;
                    if (function_exists('bc_set_security_answer_session')) {
                        bc_set_security_answer_session($db_ans);
                    }
                    $_SESSION['bc_security_quest_verified_vid'] = (int)$get_logged_user_details["vendor_id"];
                    $_SESSION['bc_security_quest_verified_user'] = (string)$get_logged_user_details["username"];
                    $_SESSION["product_purchase_response"] = "Hurray!!! Security Verification Successful";
                    $next_url = function_exists('bc_web_next_onboarding_url')
                        ? bc_web_next_onboarding_url($connection_server, $get_logged_user_details, (int)$get_logged_user_details["vendor_id"])
                        : '/web/Dashboard.php';
                    if (!$next_url || stripos($next_url, 'SecurityQuest.php') !== false) {
                        $next_url = '/web/Dashboard.php';
                    }
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        @session_write_close();
                    }
                    header("Location: " . $next_url);
                    exit();
                }else{
                    //Invalid Security Answer, Try Again
                    $json_response_array = array("desc" => "Invalid Security Answer, Try Again");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                //Security Answer Must Be Between 3-20 Charaters Without Special Charaters
                $json_response_array = array("desc" => "Security Answer Must Be Between 3-20 Charaters Without Special Charaters");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            //Security Answer Cannot Be Empty
            $json_response_array = array("desc" => "Security Answer Cannot Be Empty");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["reset-answer"])){
        $quest = trim(strip_tags((string)($_POST["quest"] ?? '')));
        $answer = trim(strip_tags(strtolower((string)($_POST["answer"] ?? ''))));
        $pass = (string)($_POST["pass"] ?? '');
        if(!empty($quest) && is_numeric($quest) && !empty($answer)){
            if((strlen($answer) >= 3) && (strlen($answer) <= 20)){
                $stored_pw = (string)($get_logged_user_details["password"] ?? '');
                $pass_ok = function_exists('bc_verify_password')
                    ? bc_verify_password($pass, $stored_pw)
                    : ($stored_pw !== '' && hash_equals(strtolower($stored_pw), md5(trim(strip_tags($pass)))));
    			if($pass_ok){
    			    alterUser($get_logged_user_details["username"], "security_quest", $quest);
                    alterUser($get_logged_user_details["username"], "security_answer", $answer);
                    unset($_SESSION["reset-security-detail"], $_SESSION['_security_answer_hash'], $_SESSION['bc_security_quest_verified_vid'], $_SESSION['bc_security_quest_verified_user']);
                    setcookie("security_answer", "", time() - 3600, "/");
                    setcookie("security_answer", "", time() - 3600, "/web/");
                    unset($_COOKIE["security_answer"]);
                    //Security Details Resets Successfully
                    $json_response_array = array("desc" => "Security Details Resets Successfully");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    //Incorrect Password
                    $json_response_array = array("desc" => "Incorrect Password");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                //Security Answer Must Be Between 3-20 Charaters Without Special Charaters
                $json_response_array = array("desc" => "Security Answer Must Be Between 3-20 Charaters Without Special Charaters");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            //Security Answer Cannot Be Empty
            $json_response_array = array("desc" => "Security Answer Cannot Be Empty");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["reset-detail"])){
        $_SESSION["reset-security-detail"] = "reset";
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["cancel-reset"])){
        unset($_SESSION["reset-security-detail"]);
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    $sq_db_ans = strtolower(trim((string)($get_logged_user_details["security_answer"] ?? '')));
    $sq_cookie_ans = strtolower(trim((string)($_COOKIE["security_answer"] ?? '')));
    $sq_sess_ok = !empty($_SESSION['bc_security_quest_verified_user'])
        && (int)($_SESSION['bc_security_quest_verified_vid'] ?? 0) === (int)$get_logged_user_details["vendor_id"]
        && (string)$_SESSION['bc_security_quest_verified_user'] === (string)$get_logged_user_details["username"]
        && function_exists('bc_verify_security_answer') && $sq_db_ans !== '' && bc_verify_security_answer($sq_db_ans);
    $sq_verified = $sq_db_ans !== '' && (($sq_cookie_ans !== '' && hash_equals($sq_db_ans, $sq_cookie_ans)) || $sq_sess_ok);

    if ($sq_verified && !isset($_SESSION["reset-security-detail"])) {
        $next_url = function_exists('bc_web_next_onboarding_url')
            ? bc_web_next_onboarding_url($connection_server, $get_logged_user_details, (int)$get_logged_user_details["vendor_id"])
            : '/web/Dashboard.php';
        if (!$next_url || stripos($next_url, 'SecurityQuest.php') !== false) {
            $next_url = '/web/Dashboard.php';
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }
        header("Location: " . $next_url);
        exit();
    }
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Security Question | " . ($get_all_site_details["site_title"]));
?>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "SECURITY QUESTION", "crumb" => "Home / SecurityQuest")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card shadow-sm border-0 p-4 rounded-4">
                <div class="text-center mb-4">
                    <div class="bg-primary bg-opacity-10 text-dark-primary d-inline-flex align-items-center justify-content-center rounded-circle mb-3" style="width: 60px; height: 60px;">
                        <i class="bi bi-shield-lock fs-2"></i>
                    </div>
                    <h4 class="fw-bold">Identity Verification</h4>
                    <p class="text-muted small">Please verify your identity to proceed to your dashboard.</p>
                </div>

                <?php
                if(!$sq_verified){ ?>
                    <?php if(!isset($_SESSION["reset-security-detail"])){ ?>
                        <?php if(empty(trim((string)($get_logged_user_details["security_quest"] ?? ''))) || empty($sq_db_ans) || (strlen($sq_db_ans) < 3) || (strlen($sq_db_ans) > 20)){ ?>
                        <form method="post" action=""><?php echo bc_csrf_field(); ?>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-uppercase text-muted">Set Security Question</label>
                                <select name="quest" class="form-select form-control-lg" required>
                                    <option value="" default hidden selected>Select a Question</option>
                                    <?php
                                        $get_security_quest_details = mysqli_query($connection_server, "SELECT * FROM sas_security_quests");
                                        while($security_details = mysqli_fetch_assoc($get_security_quest_details)){
                                            echo '<option value="'.$security_details["id"].'">'.$security_details["quest"].'</option>';
                                        }
                                    ?>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-uppercase text-muted">Set Your Secret Answer</label>
                                <input name="answer" type="text" class="form-control form-control-lg" placeholder="e.g. Bulldog" pattern="[0-9a-zA-Z ]{3,20}" required/>
                            </div>
                            <button name="set-answer" type="submit" class="btn btn-primary btn-lg w-100 shadow-sm py-3 fw-bold rounded-3">
                                SAVE SECURITY DETAILS
                            </button>
                        </form>
                        <?php } ?>

                        <?php if(!empty(trim((string)($get_logged_user_details["security_quest"] ?? ''))) && !empty($sq_db_ans) && (strlen($sq_db_ans) >= 3) && (strlen($sq_db_ans) <= 20)){
                            $get_security_quest_q = mysqli_query($connection_server, "SELECT * FROM sas_security_quests WHERE id='".mysqli_real_escape_string($connection_server, (string)$get_logged_user_details["security_quest"])."'");
                            $get_security_quest = $get_security_quest_q ? mysqli_fetch_array($get_security_quest_q) : null;
                        ?>
                        <div class="alert alert-light border-0 py-3 mb-4 text-center">
                            <h6 class="fw-bold text-primary mb-1">Question:</h6>
                            <div class="fs-5 text-dark"><?php echo htmlspecialchars((string)($get_security_quest["quest"] ?? "Security Question"), ENT_QUOTES, "UTF-8"); ?></div>
                        </div>

                        <form method="post" action=""><?php echo bc_csrf_field(); ?>
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-uppercase text-muted text-center d-block">Enter Your Answer</label>
                                <input name="answer" type="text" class="form-control form-control-lg text-center" placeholder="Answer here" pattern="[0-9a-zA-Z ]{3,20}" required/>
                            </div>
                            <button name="submit-answer" type="submit" class="btn btn-primary btn-lg w-100 shadow-sm py-3 fw-bold rounded-3 mb-3 text-uppercase">
                                Verify & Proceed
                            </button>
                        </form>
                        <form method="post" action=""><?php echo bc_csrf_field(); ?>
                            <button name="reset-detail" type="submit" class="btn btn-outline-warning w-100 border-0 btn-sm text-decoration-none">
                                Reset Security Detail?
                            </button>
                        </form>
                        <?php } ?>
                    <?php }else{ ?>
                        <h5 class="fw-bold mb-4 text-center">Reset Security Details</h5>
                        <form method="post" action=""><?php echo bc_csrf_field(); ?>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-uppercase text-muted">New Security Question</label>
                                <select name="quest" class="form-select" required>
                                    <option value="" default hidden selected>Choose Question</option>
                                    <?php
                                        $get_security_quest_details = mysqli_query($connection_server, "SELECT * FROM sas_security_quests");
                                        while($security_details = mysqli_fetch_assoc($get_security_quest_details)){
                                            echo '<option value="'.$security_details["id"].'">'.$security_details["quest"].'</option>';
                                        }
                                    ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-uppercase text-muted">New Secret Answer</label>
                                <input name="answer" type="text" class="form-control" placeholder="New Answer" pattern="[0-9a-zA-Z ]{3,20}" required/>
                            </div>
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-uppercase text-muted">Account Password</label>
                                <input name="pass" type="password" class="form-control" placeholder="Enter password to confirm" required/>
                            </div>
                            <button name="reset-answer" type="submit" class="btn btn-warning btn-lg w-100 shadow-sm py-3 fw-bold rounded-3 mb-3">
                                CONFIRM RESET
                            </button>
                        </form>
                        <form method="post" action=""><?php echo bc_csrf_field(); ?>
                            <button name="cancel-reset" type="submit" class="btn btn-link w-100 text-danger text-decoration-none small">
                                Cancel
                            </button>
                        </form>
                    <?php } ?>
                <?php }else{ ?>
                    <div class="alert alert-info text-center">
                        <i class="bi bi-info-circle me-2"></i> Security question verified.
                        <div class="mt-3">
                            <a href="Dashboard.php" class="btn btn-primary fw-bold px-4">Proceed to Dashboard</a>
                        </div>
                    </div>
                <?php } ?>
            </div>
        </div>
      </div>
    </section>
	
	<?php bc_app_foot(); ?>
