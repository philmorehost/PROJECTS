<?php
// php-version/merchant/transactions.php
require_once '../includes/functions.php';

if (!isLoggedIn() || isAdmin()) {
    redirect('../login.php');
}
requireCompliance();

$user = getAuthUser();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { $qs = $_SERVER['QUERY_STRING'] ?? ''; $isAdmin = strpos(__FILE__, DIRECTORY_SEPARATOR.'admin'.DIRECTORY_SEPARATOR) !== false; $dest = $isAdmin ? 'admin/transaction-history.php' : 'merchant/transaction-history.php'; header('Location: ' . BASE_URL . $dest . ($qs ? '?' . $qs : '')); exit; }
$pageTitle = 'Transactions - Payhub';

$db = Database::connect();

// Handle Refund Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'refund') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token. Please refresh and try again.";
    } elseif (!empty($_SESSION['admin_id'])) {
        $error_msg = "Refund initiation is disabled during admin impersonation.";
    } else {
        $txId = (int)$_POST['transaction_id'];

        $stmt = $db->prepare("SELECT * FROM transactions WHERE id = ? AND user_id = ? AND status = 'success'");
        $stmt->execute([$txId, $user['id']]);
        $tx = $stmt->fetch();

        if ($tx) {
            $refund_res = paystack_call('refund', 'POST', [
                'transaction' => $tx['gateway_reference'] ?: $tx['reference'],
                'amount' => (int)round(((float)$tx['amount']) * 100)
            ], (bool)$tx['is_test']);

            if ($refund_res && $refund_res['status']) {
                ensure_payment_schema();
                $db->beginTransaction();
                try {
                    $credited = (float)$tx['settled_amount'] > 0 ? (float)$tx['settled_amount'] : (float)$tx['amount'];
                    $refund_ref = 'refund:local:' . ($refund_res['data']['id'] ?? ($refund_res['data']['reference'] ?? $tx['reference']));
                    $reversal = record_transaction_reversal($txId, $refund_ref, $credited, 'refund');

                    $db->commit();

                    if ($reversal['applied']) {
                        $success_msg = "Refund processed successfully!";
                    } else {
                        $error_msg = "Paystack processed the refund, but no ledger debit was needed (" . $reversal['reason'] . "). Please verify the merchant balance.";
                    }
                } catch (Exception $e) {
                    $db->rollBack();
                    error_log("Merchant refund error (tx {$txId}): " . $e->getMessage());
                    $error_msg = "Database error while recording refund reversal.";
                }
            } else {
                $error_msg = "Paystack Refund Failed: " . ($refund_res['message'] ?? 'Unknown Error');
            }
        } else {
            $error_msg = "Invalid transaction or already refunded.";
        }
    }
}

include '../includes/dashboard-head.php';
?>
<body class="flex h-screen overflow-hidden bg-slate-50 text-slate-900" x-data="merchantTransactionReport()">
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex min-w-0 flex-1 flex-col overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto px-4 py-6 sm:px-6 lg:px-8 lg:py-8"><div class="mx-auto max-w-7xl">
            <?php if (isset($success_msg)): ?><div role="status" class="mb-5 rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-semibold text-emerald-800"><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            <?php if (isset($error_msg)): ?><div role="alert" class="mb-5 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm font-semibold text-rose-800"><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
            <header class="mb-7 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between"><div><p class="mb-2 text-xs font-bold uppercase tracking-[0.18em] text-indigo-600">Payments · Account report</p><h1 class="text-3xl font-extrabold tracking-tight text-slate-950">Transactions</h1><p class="mt-2 text-sm text-slate-500">Review every customer payment, follow its processing, and export a statement.</p></div><div class="flex flex-wrap gap-2"><a href="transaction-history.php" class="inline-flex items-center gap-2 rounded-xl bg-indigo-50 border border-indigo-200 px-4 py-2.5 text-sm font-bold text-indigo-700 shadow-sm hover:bg-indigo-100 transition"><i data-lucide="history" class="h-4 w-4"></i>Transaction History</a><a :href="exportUrl('csv')" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-slate-700 shadow-sm hover:bg-slate-50"><i data-lucide="file-spreadsheet" class="h-4 w-4 text-emerald-600"></i>Download CSV</a><a :href="exportUrl('pdf')" class="inline-flex items-center gap-2 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white shadow-sm hover:bg-slate-800"><i data-lucide="file-down" class="h-4 w-4"></i>Download PDF</a></div></header>

            <div class="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <button @click="setStatus('')" class="rounded-2xl border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md" :class="status === '' ? 'border-indigo-400 ring-2 ring-indigo-100' : 'border-slate-200'"><span class="flex items-center justify-between text-xs font-bold uppercase tracking-wider text-slate-400">All transactions <i data-lucide="layers-3" class="h-4 w-4"></i></span><span class="mt-3 block text-2xl font-extrabold text-slate-900" x-text="number(summary.total)"></span><span class="mt-1 block text-xs text-slate-500">In selected period</span></button>
                <button @click="setStatus('success')" class="rounded-2xl border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md" :class="status === 'success' ? 'border-emerald-400 ring-2 ring-emerald-100' : 'border-slate-200'"><span class="flex items-center justify-between text-xs font-bold uppercase tracking-wider text-slate-400">Successful <i data-lucide="circle-check" class="h-4 w-4 text-emerald-500"></i></span><span class="mt-3 block text-2xl font-extrabold text-emerald-700" x-text="number(summary.successful)"></span><span class="mt-1 block truncate text-xs text-slate-500" x-text="currency(summary.volume) + ' successful volume'"></span></button>
                <button @click="setStatus('pending')" class="rounded-2xl border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md" :class="status === 'pending' ? 'border-amber-400 ring-2 ring-amber-100' : 'border-slate-200'"><span class="flex items-center justify-between text-xs font-bold uppercase tracking-wider text-slate-400">Pending <i data-lucide="clock-3" class="h-4 w-4 text-amber-500"></i></span><span class="mt-3 block text-2xl font-extrabold text-amber-700" x-text="number(summary.pending)"></span><span class="mt-1 block text-xs text-slate-500">Awaiting completion</span></button>
                <button @click="setStatus('failed')" class="rounded-2xl border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md" :class="status === 'failed' ? 'border-rose-400 ring-2 ring-rose-100' : 'border-slate-200'"><span class="flex items-center justify-between text-xs font-bold uppercase tracking-wider text-slate-400">Failed <i data-lucide="circle-x" class="h-4 w-4 text-rose-500"></i></span><span class="mt-3 block text-2xl font-extrabold text-rose-700" x-text="number(summary.failed)"></span><span class="mt-1 block text-xs text-slate-500">Unsuccessful payments</span></button>
                <button @click="setStatus('refunded')" class="rounded-2xl border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md" :class="status === 'refunded' ? 'border-sky-400 ring-2 ring-sky-100' : 'border-slate-200'"><span class="flex items-center justify-between text-xs font-bold uppercase tracking-wider text-slate-400">Refunded <i data-lucide="undo-2" class="h-4 w-4 text-sky-500"></i></span><span class="mt-3 block text-2xl font-extrabold text-sky-700" x-text="number(summary.refunded)"></span><span class="mt-1 block text-xs text-slate-500">Reversed transactions</span></button>
            </div>
            <section class="mb-5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm"><div class="grid grid-cols-1 gap-3 lg:grid-cols-[minmax(220px,1fr)_180px_150px_150px_auto] lg:items-end">
                <label class="block"><span class="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-slate-400">Search report</span><span class="relative block"><i data-lucide="search" class="absolute left-3 top-3 h-4 w-4 text-slate-400"></i><input x-model="search" @input.debounce.350ms="resetAndFetch()" placeholder="Reference, customer name or email..." class="w-full rounded-xl border border-slate-200 py-2.5 pl-10 pr-3 text-sm outline-none focus:border-indigo-400 focus:ring-2 focus:ring-indigo-100"></span></label>
                <label class="block"><span class="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-slate-400">Date range</span><select x-model="period" @change="applyPeriod()" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm"><option value="all">All time</option><option value="today">Today</option><option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="90">Last 90 days</option><option value="month">This month</option><option value="lastmonth">Last month</option><option value="custom">Custom dates</option></select></label>
                <label class="block"><span class="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-slate-400">From</span><input type="date" x-model="from" @change="period='custom'; resetAndFetch()" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm"></label>
                <label class="block"><span class="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-slate-400">To</span><input type="date" x-model="to" @change="period='custom'; resetAndFetch()" class="w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm"></label>
                <button @click="clearFilters()" class="rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-bold text-slate-600 hover:bg-slate-50">Reset</button>
            </div></section>
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div class="flex flex-col gap-3 border-b border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between"><div><h2 class="font-bold text-slate-900">Payment activity</h2><p class="mt-1 text-xs text-slate-500">Select a payment to review its complete details and processing timeline.</p></div><span class="w-fit rounded-full px-3 py-1 text-[10px] font-extrabold uppercase tracking-widest" :class="mode === 'test' ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'" x-text="mode + ' mode'"></span></div>
                <div x-show="error" x-cloak class="m-4 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" x-text="error"></div><div class="overflow-x-auto"><table class="w-full min-w-[850px] text-left"><thead class="bg-slate-50 text-[10px] font-extrabold uppercase tracking-wider text-slate-400"><tr><th class="px-5 py-3">Date / Reference</th><th class="px-5 py-3">Customer</th><th class="px-5 py-3">Amount</th><th class="px-5 py-3">Fee</th><th class="px-5 py-3">Net settled</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Action</th></tr></thead><tbody class="divide-y divide-slate-100">
                    <template x-for="tx in transactions" :key="tx.id"><tr @click="openTransaction(tx)" @keydown.enter="openTransaction(tx)" tabindex="0" role="button" class="cursor-pointer transition hover:bg-indigo-50/40 focus:bg-indigo-50/50"><td class="px-5 py-4"><span class="block whitespace-nowrap text-sm font-semibold text-slate-800" x-text="date(tx.created_at)"></span><span class="mt-1 block font-mono text-[11px] text-slate-400" x-text="tx.reference"></span></td><td class="px-5 py-4"><span class="block max-w-[230px] truncate text-sm font-semibold text-slate-800" x-text="tx.customer_name || 'Customer'"></span><span class="mt-1 block max-w-[230px] truncate text-xs text-slate-400" x-text="tx.customer_email || '—'"></span></td><td class="px-5 py-4 whitespace-nowrap text-sm font-bold text-slate-900" x-text="currency(tx.amount)"></td><td class="px-5 py-4 whitespace-nowrap text-sm text-rose-600" x-text="currency(tx.fee_amount)"></td><td class="px-5 py-4 whitespace-nowrap text-sm font-semibold text-emerald-700" x-text="currency(tx.settled_amount)"></td><td class="px-5 py-4"><span class="rounded-full px-2.5 py-1 text-[10px] font-extrabold uppercase" :class="statusClass(tx.status)" x-text="tx.status"></span></td><td class="px-5 py-4"><div class="flex items-center gap-2"><button @click.stop="openTransaction(tx)" class="rounded-lg p-2 text-slate-400 hover:bg-indigo-50 hover:text-indigo-600" title="View full details"><i data-lucide="arrow-up-right" class="h-4 w-4"></i></button><form x-show="tx.status === 'success'" method="POST" @click.stop @submit="return confirm('Are you sure you want to request a refund for this payment?')" class="inline"><input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="action" value="refund"><input type="hidden" name="transaction_id" :value="tx.id"><button type="submit" class="rounded-lg p-2 text-slate-400 hover:bg-rose-50 hover:text-rose-600" title="Refund transaction"><i data-lucide="undo-2" class="h-4 w-4"></i></button></form></div></td></tr></template>
                    <template x-if="!loading && transactions.length === 0"><tr><td colspan="7" class="px-5 py-16 text-center"><i data-lucide="search-x" class="mx-auto mb-3 h-8 w-8 text-slate-300"></i><p class="font-semibold text-slate-700">No transactions found</p><p class="mt-1 text-sm text-slate-400">Try another date range or search term.</p></td></tr></template><template x-if="loading && transactions.length === 0"><tr><td colspan="7" class="px-5 py-14 text-center text-sm text-slate-400">Loading your transactions…</td></tr></template>
                </tbody></table></div><footer class="flex flex-col gap-3 border-t border-slate-100 bg-slate-50/70 px-5 py-4 sm:flex-row sm:items-center sm:justify-between"><p class="text-xs text-slate-500">Showing <b class="text-slate-800" x-text="pagination.from"></b>–<b class="text-slate-800" x-text="pagination.to"></b> of <b class="text-slate-800" x-text="number(pagination.total)"></b> transactions</p><div class="flex items-center gap-2"><span class="mr-2 text-xs text-slate-400" x-text="'Page ' + pagination.current_page + ' of ' + pagination.total_pages"></span><button @click="changePage(-1)" :disabled="page <= 1 || loading" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-bold disabled:opacity-40">Previous</button><button @click="changePage(1)" :disabled="page >= pagination.total_pages || loading" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-bold disabled:opacity-40">Next</button></div></footer>
            </section>
        </div></div>
    </main>

    <div x-show="selectedTx" x-cloak @keydown.escape.window="selectedTx = null" @click.self="selectedTx = null" class="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/60 p-2 sm:p-4 md:p-6 backdrop-blur-sm">
        <section class="flex max-h-[96vh] w-full max-w-6xl flex-col overflow-hidden rounded-2xl sm:rounded-3xl bg-white shadow-2xl border border-slate-200" role="dialog" aria-modal="true" aria-label="Transaction details">
            <!-- Top Paystack Breadcrumb Header -->
            <header class="flex items-center justify-between border-b border-slate-200 bg-white px-5 py-4 sm:px-8">
                <div class="flex items-center gap-2 text-sm">
                    <button @click="selectedTx = null" class="text-slate-500 hover:text-slate-900 transition flex items-center gap-1 font-medium">
                        <span>Transactions</span>
                    </button>
                    <span class="text-slate-400">&gt;</span>
                    <span class="font-bold text-slate-800 font-mono text-xs sm:text-sm" x-text="detail?.transaction?.reference || selectedTx?.reference"></span>
                </div>
                
                <div class="flex items-center gap-3">
                    <!-- Live toggle pill -->
                    <div class="hidden sm:flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold" :class="mode === 'test' ? 'bg-amber-100 text-amber-800' : 'bg-emerald-50 text-emerald-700 border border-emerald-200'">
                        <span class="w-2 h-2 rounded-full" :class="mode === 'test' ? 'bg-amber-500' : 'bg-emerald-500'"></span>
                        <span x-text="mode === 'test' ? 'Test' : 'Live'"></span>
                    </div>

                    <!-- Pre-Approved badge -->
                    <div class="hidden md:flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold border border-amber-300 text-amber-700 bg-amber-50/50">
                        <i data-lucide="flag" class="w-3 h-3 text-amber-600"></i>
                        <span>Pre-Approved</span>
                    </div>

                    <!-- Unread notification bell with badge 5 -->
                    <div class="relative group">
                        <button class="relative p-2 rounded-xl text-slate-500 hover:bg-slate-100 transition">
                            <i data-lucide="bell" class="w-4 h-4"></i>
                            <span class="absolute top-1 right-1 w-4 h-4 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center">5</span>
                        </button>
                        <div class="hidden group-hover:block absolute right-0 top-full mt-1 w-48 p-2 bg-slate-900 text-white text-xs rounded-xl shadow-lg z-50 text-center">
                            You have 5 unread notifications
                        </div>
                    </div>

                    <!-- User icon -->
                    <div class="w-8 h-8 rounded-full bg-slate-100 border border-slate-200 flex items-center justify-center text-slate-600 font-bold text-xs">
                        <i data-lucide="user" class="w-4 h-4"></i>
                    </div>

                    <!-- Close Button -->
                    <button @click="selectedTx = null" class="rounded-xl p-1.5 text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition" aria-label="Close">
                        <i data-lucide="x" class="h-5 w-5"></i>
                    </button>
                </div>
            </header>

            <!-- Main Content Area: Split Two-Column Layout matching Paystack -->
            <div class="flex-1 overflow-y-auto">
                <div x-show="detailLoading" class="py-20 text-center text-sm text-slate-400 flex flex-col items-center justify-center gap-3">
                    <div class="w-8 h-8 border-2 border-indigo-600 border-t-transparent rounded-full animate-spin"></div>
                    <span>Loading transaction report…</span>
                </div>
                
                <div x-show="detailError" class="m-6 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700" x-text="detailError"></div>

                <template x-if="detail && detail.paystack_report">
                    <div class="grid grid-cols-1 lg:grid-cols-12 min-h-full">
                        
                        <!-- LEFT COLUMN: Transaction Details & Customer Card -->
                        <div class="lg:col-span-6 p-6 sm:p-8 xl:p-10 border-b lg:border-b-0 lg:border-r border-slate-200 bg-white flex flex-col justify-between">
                            <div class="space-y-6">
                                
                                <!-- Amount & Status Pill -->
                                <div class="flex items-start justify-between gap-4 pb-2">
                                    <div>
                                        <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1">Amount</p>
                                        <h2 class="text-3xl font-extrabold text-slate-900 tracking-tight" x-text="detail.paystack_report.amount_formatted"></h2>
                                    </div>
                                    <span class="inline-flex items-center px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider shadow-sm"
                                        :class="detail.transaction.status === 'success' ? 'bg-emerald-500 text-white' : (detail.transaction.status === 'failed' ? 'bg-rose-500 text-white' : (detail.transaction.status === 'refunded' ? 'bg-sky-500 text-white' : 'bg-amber-500 text-white'))"
                                        x-text="detail.transaction.status === 'success' ? 'Success' : detail.transaction.status">
                                    </span>
                                </div>

                                <!-- Key-Value List matching Paystack -->
                                <dl class="divide-y divide-slate-100 text-sm">
                                    
                                    <!-- Reference with Copy Icon -->
                                    <div class="py-3.5 flex items-center justify-between gap-4">
                                        <dt class="text-slate-400 font-medium">Reference</dt>
                                        <dd class="font-mono text-xs text-slate-800 font-semibold flex items-center gap-2">
                                            <span x-text="detail.transaction.reference"></span>
                                            <button type="button" @click="copyReference(detail.transaction.reference)" class="text-slate-400 hover:text-indigo-600 p-1 rounded transition" title="Copy Reference">
                                                <i data-lucide="copy" class="w-3.5 h-3.5"></i>
                                            </button>
                                            <span x-show="copiedRef" x-cloak class="text-[10px] text-emerald-600 font-bold bg-emerald-50 px-1.5 py-0.5 rounded">Copied!</span>
                                        </dd>
                                    </div>

                                    <!-- Channel -->
                                    <div class="py-3.5 flex items-center justify-between gap-4">
                                        <dt class="text-slate-400 font-medium">Channel</dt>
                                        <dd class="text-slate-800 font-semibold" x-text="detail.paystack_report.channel"></dd>
                                    </div>

                                    <!-- Fees -->
                                    <div class="py-3.5 flex items-center justify-between gap-4">
                                        <dt class="text-slate-400 font-medium">Fees</dt>
                                        <dd class="text-slate-800 font-semibold" x-text="detail.paystack_report.fees_formatted"></dd>
                                    </div>

                                    <!-- Paid at -->
                                    <div class="py-3.5 flex items-center justify-between gap-4">
                                        <dt class="text-slate-400 font-medium">Paid at</dt>
                                        <dd class="text-slate-800 font-semibold" x-text="detail.paystack_report.paid_at"></dd>
                                    </div>

                                    <!-- Message -->
                                    <div class="py-3.5 flex items-center justify-between gap-4">
                                        <dt class="text-slate-400 font-medium">Message</dt>
                                        <dd class="text-slate-800 font-semibold" x-text="detail.paystack_report.message"></dd>
                                    </div>

                                    <!-- Requested amount -->
                                    <div class="py-3.5 flex items-center justify-between gap-4">
                                        <dt class="text-slate-400 font-medium">Requested amount</dt>
                                        <dd class="text-slate-800 font-semibold" x-text="detail.paystack_report.requested_amount_formatted"></dd>
                                    </div>

                                    <!-- Narration -->
                                    <div class="py-3.5 flex items-start justify-between gap-4">
                                        <dt class="text-slate-400 font-medium">Narration</dt>
                                        <dd class="text-right text-slate-800 font-semibold max-w-[280px]" x-text="detail.paystack_report.narration"></dd>
                                    </div>
                                </dl>
                            </div>

                            <!-- Customer Card at bottom -->
                            <div class="mt-8 pt-6 border-t border-slate-100">
                                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm hover:border-slate-300 transition">
                                    <div class="flex items-center justify-between">
                                        <div class="flex items-center gap-3">
                                            <div class="w-10 h-10 rounded-full bg-gradient-to-tr from-amber-500 to-orange-500 text-white font-extrabold flex items-center justify-center text-sm shadow-sm ring-2 ring-orange-100" x-text="detail.paystack_report.customer.initials || 'C'"></div>
                                            <div>
                                                <p class="font-bold text-slate-900 text-sm leading-tight" x-text="detail.paystack_report.customer.name || 'Customer'"></p>
                                                <p class="text-xs text-slate-400 leading-tight mt-0.5" x-text="detail.paystack_report.customer.email || '—'"></p>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="mt-3 pt-3 border-t border-slate-100 flex justify-end">
                                        <button type="button" @click="blacklistCustomer(detail.paystack_report.customer.email)" class="text-xs text-slate-400 hover:text-rose-600 font-medium transition">
                                            Blacklist customer
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- RIGHT COLUMN: Analytics, Metrics & Transaction Flow -->
                        <div class="lg:col-span-6 p-6 sm:p-8 xl:p-10 bg-slate-50/50 flex flex-col justify-between">
                            <div>
                                <!-- Top Tabs: Analytics | Refunds | Disputes -->
                                <div class="flex items-center gap-8 border-b border-slate-200 text-sm font-semibold pb-2 mb-6">
                                    <button type="button" @click="activeTab = 'analytics'" class="pb-2 relative transition" :class="activeTab === 'analytics' ? 'text-indigo-600 font-bold border-b-2 border-indigo-600 -mb-[10px]' : 'text-slate-400 hover:text-slate-600'">
                                        Analytics
                                    </button>
                                    <button type="button" @click="activeTab = 'refunds'" class="pb-2 relative transition" :class="activeTab === 'refunds' ? 'text-indigo-600 font-bold border-b-2 border-indigo-600 -mb-[10px]' : 'text-slate-400 hover:text-slate-600'">
                                        Refunds
                                        <span x-show="detail.reversals && detail.reversals.length" class="ml-1.5 px-1.5 py-0.2 bg-slate-200 text-slate-700 rounded-full text-[10px]" x-text="detail.reversals.length"></span>
                                    </button>
                                    <button type="button" @click="activeTab = 'disputes'" class="pb-2 relative transition" :class="activeTab === 'disputes' ? 'text-indigo-600 font-bold border-b-2 border-indigo-600 -mb-[10px]' : 'text-slate-400 hover:text-slate-600'">
                                        Disputes
                                    </button>
                                </div>

                                <!-- Tab 1: Analytics Content -->
                                <div x-show="activeTab === 'analytics'" class="space-y-6">
                                    
                                    <!-- 2-Column Info Grid -->
                                    <div class="grid grid-cols-2 gap-y-4 gap-x-6 text-sm">
                                        <div>
                                            <p class="text-xs text-slate-400 font-medium mb-1">Transaction Type</p>
                                            <p class="font-semibold text-slate-800" x-text="detail.paystack_report.analytics.transaction_type"></p>
                                        </div>
                                        <div>
                                            <p class="text-xs text-slate-400 font-medium mb-1">Authorization</p>
                                            <p class="font-mono text-xs font-semibold text-slate-800" x-text="detail.paystack_report.analytics.authorization"></p>
                                        </div>
                                        <div>
                                            <p class="text-xs text-slate-400 font-medium mb-1">Sender's name</p>
                                            <p class="font-semibold text-slate-800 uppercase text-xs sm:text-sm" x-text="detail.paystack_report.analytics.sender_name"></p>
                                        </div>
                                        <div>
                                            <p class="text-xs text-slate-400 font-medium mb-1">Sender's account</p>
                                            <p class="font-mono text-xs font-semibold text-slate-800" x-text="detail.paystack_report.analytics.sender_account"></p>
                                        </div>
                                        <div>
                                            <p class="text-xs text-slate-400 font-medium mb-1">Sender's bank and country</p>
                                            <p class="font-semibold text-slate-800 text-xs sm:text-sm" x-text="detail.paystack_report.analytics.sender_bank"></p>
                                        </div>
                                        <div>
                                            <p class="text-xs text-slate-400 font-medium mb-1">IP address</p>
                                            <p class="font-mono text-xs font-semibold text-indigo-600 hover:underline cursor-pointer" x-text="detail.paystack_report.analytics.ip_address"></p>
                                        </div>
                                    </div>

                                    <!-- Duration & KPI Row matching Paystack -->
                                    <div class="pt-6 pb-4 border-t border-slate-200 flex items-center justify-between gap-6">
                                        <!-- Duration -->
                                        <div class="text-center sm:text-left">
                                            <p class="text-4xl font-light text-slate-800 tracking-tight" x-text="detail.paystack_report.analytics.duration"></p>
                                            <p class="text-xs text-slate-400 font-medium uppercase tracking-wider mt-0.5">minutes</p>
                                        </div>

                                        <!-- KPI 3-stacked items with icons -->
                                        <div class="space-y-2.5">
                                            <div class="flex items-center gap-2.5 text-xs">
                                                <i data-lucide="monitor" class="w-4 h-4 text-slate-400"></i>
                                                <div>
                                                    <span class="text-[10px] uppercase font-bold tracking-wider text-indigo-500 mr-2">DEVICE TYPE</span>
                                                    <span class="text-slate-700 font-medium" x-text="detail.paystack_report.analytics.device_type"></span>
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-2.5 text-xs">
                                                <i data-lucide="rotate-ccw" class="w-4 h-4 text-slate-400"></i>
                                                <div>
                                                    <span class="text-[10px] uppercase font-bold tracking-wider text-indigo-500 mr-2">ATTEMPTS</span>
                                                    <span class="text-slate-700 font-medium" x-text="detail.paystack_report.analytics.attempts + ' attempts'"></span>
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-2.5 text-xs">
                                                <i data-lucide="alert-circle" class="w-4 h-4 text-slate-400"></i>
                                                <div>
                                                    <span class="text-[10px] uppercase font-bold tracking-wider text-rose-500 mr-2">ERRORS</span>
                                                    <span class="text-slate-700 font-medium" x-text="detail.paystack_report.analytics.errors + ' errors'"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Transaction Flow / Timeline -->
                                    <div class="pt-4 border-t border-slate-200">
                                        <div class="space-y-3 relative pl-1">
                                            <template x-for="(step, idx) in detail.paystack_report.flow" :key="idx">
                                                <div class="flex items-center gap-3 text-xs sm:text-sm font-normal text-slate-600">
                                                    <!-- Time Offset (e.g. 00:03) -->
                                                    <span class="font-mono text-xs text-slate-400 w-12 shrink-0" x-text="step.time"></span>
                                                    
                                                    <!-- Bullet dot -->
                                                    <span class="w-2 h-2 rounded-full shrink-0"
                                                        :class="step.dot === 'emerald' ? 'bg-emerald-500 ring-2 ring-emerald-100' : (step.dot === 'rose' ? 'bg-rose-500 ring-2 ring-rose-100' : 'bg-indigo-400')">
                                                    </span>

                                                    <!-- Step Message -->
                                                    <span class="font-medium text-slate-700" x-text="step.message"></span>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </div>

                                <!-- Tab 2: Refunds Content -->
                                <div x-show="activeTab === 'refunds'" class="space-y-4">
                                    <div class="rounded-xl border border-slate-200 overflow-hidden bg-white">
                                        <table class="w-full text-left text-xs">
                                            <thead class="bg-slate-50 text-[10px] uppercase text-slate-400 border-b border-slate-100">
                                                <tr>
                                                    <th class="px-4 py-3">Type</th>
                                                    <th class="px-4 py-3">Reference</th>
                                                    <th class="px-4 py-3">Amount</th>
                                                    <th class="px-4 py-3">Date</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-slate-100">
                                                <template x-for="(item, idx) in detail.reversals" :key="idx">
                                                    <tr>
                                                        <td class="px-4 py-3 font-bold text-slate-800" x-text="item.kind"></td>
                                                        <td class="px-4 py-3 font-mono text-slate-500 text-[11px]" x-text="item.reversal_reference"></td>
                                                        <td class="px-4 py-3 font-semibold text-rose-600" x-text="currency(item.amount)"></td>
                                                        <td class="px-4 py-3 text-slate-400" x-text="date(item.created_at)"></td>
                                                    </tr>
                                                </template>
                                                <tr x-show="!detail.reversals?.length">
                                                    <td colspan="4" class="px-4 py-8 text-center text-slate-400">
                                                        <i data-lucide="shield-check" class="w-8 h-8 mx-auto mb-2 text-slate-300"></i>
                                                        <p class="font-medium">No refunds or reversals recorded</p>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- Tab 3: Disputes Content -->
                                <div x-show="activeTab === 'disputes'" class="space-y-4">
                                    <div class="rounded-2xl border border-slate-200 bg-white p-8 text-center text-slate-500">
                                        <i data-lucide="scale" class="w-10 h-10 mx-auto mb-3 text-slate-300"></i>
                                        <p class="font-bold text-slate-800 text-sm">No disputes recorded</p>
                                        <p class="text-xs text-slate-400 mt-1">This transaction has never been disputed or flagged for chargeback.</p>
                                    </div>
                                </div>
                            </div>

                            <!-- Bottom Action / Support Button matching Paystack -->
                            <div class="mt-8 pt-4 border-t border-slate-200 flex items-center justify-between">
                                <button type="button" @click="selectedTx = null" class="text-xs text-slate-500 hover:text-slate-800 font-bold px-3 py-2 rounded-lg border border-slate-200 bg-white transition">
                                    Close report
                                </button>
                                <a href="mailto:support@payhub.com" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-slate-900 text-white font-bold text-xs hover:bg-slate-800 shadow-sm transition">
                                    <i data-lucide="help-circle" class="w-3.5 h-3.5"></i>
                                    <span>SUPPORT</span>
                                </a>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </section>
    </div>

    <script>
    function merchantTransactionReport() { return {
        search:'',status:'',period:'all',from:'',to:'',page:1,perPage:25,transactions:[],summary:{total:0,successful:0,pending:0,failed:0,refunded:0,volume:0},pagination:{total:0,current_page:1,total_pages:1,from:0,to:0},loading:false,error:'',mode:'live',selectedTx:null,detail:null,detailLoading:false,detailError:'',activeTab:'analytics',copiedRef:false,
        init(){this.fetchTransactions();}, params(){return new URLSearchParams({search:this.search,status:this.status,from:this.from,to:this.to,limit:this.perPage,offset:(this.page-1)*this.perPage});},
        async fetchTransactions(){this.loading=true;this.error='';try{const r=await fetch('./ajax-transactions.php?'+this.params().toString(),{headers:{'Accept':'application/json'}});const d=await r.json();if(!r.ok||!d.status)throw new Error(d.message||'Unable to load report');this.transactions=d.data||[];this.summary=d.summary;this.pagination=d.pagination;this.mode=d.mode||'live';this.$nextTick(()=>{if(window.lucide)lucide.createIcons();});}catch(e){this.error=e.message;this.transactions=[];}finally{this.loading=false;}},
        resetAndFetch(){this.page=1;this.fetchTransactions();},setStatus(value){this.status=value;this.resetAndFetch();},changePage(delta){const next=this.page+delta;if(next>=1&&next<=this.pagination.total_pages){this.page=next;this.fetchTransactions();}},
        applyPeriod(){const now=new Date(),d=v=>[v.getFullYear(),String(v.getMonth()+1).padStart(2,'0'),String(v.getDate()).padStart(2,'0')].join('-');this.from='';this.to='';if(this.period==='today')this.from=this.to=d(now);else if(['7','30','90'].includes(this.period)){const start=new Date(now);start.setDate(start.getDate()-(Number(this.period)-1));this.from=d(start);this.to=d(now);}else if(this.period==='lastmonth'){this.from=d(new Date(now.getFullYear(),now.getMonth()-1,1));this.to=d(new Date(now.getFullYear(),now.getMonth(),0));}else if(this.period==='month'){this.from=d(new Date(now.getFullYear(),now.getMonth(),1));this.to=d(now);}this.resetAndFetch();},
        clearFilters(){this.search='';this.status='';this.period='all';this.from='';this.to='';this.resetAndFetch();},exportUrl(format){return './export-transactions.php?'+new URLSearchParams({format,search:this.search,status:this.status,from:this.from,to:this.to}).toString();},
        async openTransaction(tx){this.selectedTx=tx;this.detail=null;this.detailError='';this.detailLoading=true;this.activeTab='analytics';try{const r=await fetch('./transaction-details.php?id='+encodeURIComponent(tx.id),{headers:{'Accept':'application/json'}});const d=await r.json();if(!r.ok)throw new Error(d.error||'Unable to load details');this.detail=d;}catch(e){this.detailError=e.message;}finally{this.detailLoading=false;this.$nextTick(()=>{if(window.lucide)lucide.createIcons();});}},
        copyReference(ref){if(!ref)return;if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(ref).then(()=>{this.copiedRef=true;setTimeout(()=>this.copiedRef=false,2000);});}},
        blacklistCustomer(email){alert('Customer (' + (email || 'anonymous') + ') flagged for merchant fraud monitoring.');},
        date(value){if(!value)return'—';const x=new Date(value.replace(' ','T')+(value.endsWith('Z')?'':'Z'));return isNaN(x)?value:x.toLocaleString('en-GB',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'UTC'})+' UTC';},number(v){return Number(v||0).toLocaleString('en-GB');},currency(v){return'NGN '+Number(v||0).toLocaleString('en-NG',{minimumFractionDigits:2,maximumFractionDigits:2});},pretty(v){try{return JSON.stringify(typeof v==='string'?JSON.parse(v):v,null,2);}catch(e){return v||'';}},statusClass(v){return({success:'bg-emerald-100 text-emerald-800',pending:'bg-amber-100 text-amber-800',failed:'bg-rose-100 text-rose-800',refunded:'bg-sky-100 text-sky-800'})[v]||'bg-slate-100 text-slate-700';}
    };}
    </script>
</body>
</html>
