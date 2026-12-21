<?php
    $get_user_transaction_details = mysqli_query($connection_server, "SELECT * FROM sas_transactions WHERE vendor_id='".$get_logged_admin_details["id"]."' ORDER BY date DESC LIMIT 5");
    $adm_tx_searchq = isset($_GET["searchq"]) ? trim(strip_tags($_GET["searchq"])) : '';
?>
<section id="tx-lookup" class="ad2-tx-card">
    <div class="ad2-tx-card__head">
        <div class="ad2-tx-card__top">
            <h2 class="ad2-tx-card__title">Transaction Lookup</h2>
            <a href="Transactions.php" class="ad2-tx-card__viewall">
                <span>View All</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
        <form method="get" action="Transactions.php" class="ad2-tx-form">
            <div class="ad2-tx-input-wrap">
                <i class="bi bi-search ad2-tx-input-ic" aria-hidden="true"></i>
                <input style="user-select: auto;" name="searchq" type="text" value="<?php echo htmlspecialchars($adm_tx_searchq, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Reference No, Meter No, Phone Number e.t.c" class="ad2-tx-input" required/>
            </div>
            <button style="user-select: auto;" type="submit" class="ad2-tx-submit">
                <i class="bi bi-search" aria-hidden="true"></i>
                <span>Search</span>
            </button>
        </form>
    </div>
    <div class="ad2-tx-body">
        <?php
        if ($get_user_transaction_details && mysqli_num_rows($get_user_transaction_details) >= 1) {
            $query_result = $get_user_transaction_details;
            $is_admin = true;
            include("../func/history-table.php");
        } else {
            ?>
            <div class="ad2-tx-empty">
                <div class="ad2-tx-empty__ic"><i class="bi bi-search" aria-hidden="true"></i></div>
                <p class="ad2-tx-empty__title">No transactions found</p>
                <p class="ad2-tx-empty__sub">Search by reference number, meter number, or phone number above.</p>
            </div>
            <?php
        }
        ?>
    </div>
</section>
