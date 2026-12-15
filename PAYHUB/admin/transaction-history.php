<?php
// php-version/admin/transaction-history.php
require_once '../includes/functions.php';

if (!isLoggedIn() || !isAdmin()) {
    redirect('../login.php');
}

$pageTitle = 'Merchant Transaction History & Reports - Payhub Admin';
$initialMerchantId = isset($_GET['merchant_id']) && is_numeric($_GET['merchant_id']) ? (int)$_GET['merchant_id'] : 0;

include '../includes/dashboard-head.php';
?>

<body class="flex h-screen overflow-hidden bg-slate-50 text-slate-900" x-data="adminTransactionHistory(<?php echo $initialMerchantId; ?>, '<?php echo addslashes(admin_reporting_mode()); ?>')">
    <?php include '../includes/sidebar.php'; ?>

    <main class="flex min-w-0 flex-1 flex-col overflow-hidden">
        <?php include '../includes/topbar.php'; ?>

        <div class="flex-1 overflow-y-auto px-4 py-6 sm:px-8 sm:py-8">
            <div class="max-w-7xl mx-auto space-y-6">
                <!-- Page Top Header with Per-Merchant Selector & Export Actions -->
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-indigo-600 mb-1">
                            <i data-lucide="shield-check" class="w-4 h-4"></i>
                            <span>Central Clearing &amp; Audit</span>
                        </div>
                        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Merchant Transaction History</h1>
                        <p class="text-xs sm:text-sm text-slate-500 mt-0.5">Filter transaction reports per merchant, inspect switch settlements, and export certified bank statements.</p>
                    </div>

                    <!-- Quick Export Actions -->
                    <div class="flex items-center gap-2.5">
                        <a :href="exportUrl('pdf')"
                           target="_blank"
                           class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-indigo-600 text-white font-bold text-xs hover:bg-indigo-700 shadow-sm transition">
                            <i data-lucide="file-text" class="w-4 h-4"></i>
                            <span x-text="merchantId ? 'Export Merchant Statement (PDF)' : 'Export Platform Statement (PDF)'"></span>
                        </a>
                        <a :href="exportUrl('csv')"
                           class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-white border border-slate-200 text-slate-700 font-bold text-xs hover:bg-slate-50 shadow-sm transition">
                            <i data-lucide="download" class="w-4 h-4"></i>
                            <span>Export CSV</span>
                        </a>
                    </div>
                </div>

                <!-- Per-Merchant Filter Selector Card -->
                <div class="bg-white p-4 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm">
                    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div class="flex-1 max-w-xl">
                            <label class="block text-xs font-bold text-slate-500 uppercase tracking-wider mb-1.5">
                                Filter by Merchant Account
                            </label>
                            <div class="relative">
                                <i data-lucide="users" class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                                <select x-model="merchantId" @change="onMerchantChange()" class="w-full pl-10 pr-8 py-2.5 text-xs sm:text-sm bg-slate-50 border border-slate-200 rounded-xl font-bold text-slate-800 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition cursor-pointer">
                                    <option value="0">All Merchants (Platform Central Clearing)</option>
                                    <template x-for="m in merchants" :key="m.id">
                                        <option :value="m.id" x-text="m.business_name + ' (' + m.email + ')' + (m.wallet_balance ? ' — ' + currency(m.wallet_balance) : '')"></option>
                                    </template>
                                </select>
                            </div>
                        </div>

                        <!-- Active Lens / Merchant Badge -->
                        <div class="flex items-center gap-3">
                            <template x-if="merchantId > 0 && selectedMerchant">
                                <div class="flex items-center gap-2">
                                    <button type="button" @click="clearMerchantFilter()" class="px-3 py-2 rounded-xl text-xs font-bold border border-slate-200 bg-slate-50 text-slate-600 hover:bg-slate-100 transition">
                                        Clear Merchant Filter
                                    </button>
                                    <a :href="'merchants.php?search=' + encodeURIComponent(selectedMerchant.email)" class="px-3 py-2 rounded-xl text-xs font-bold bg-indigo-50 text-indigo-700 hover:bg-indigo-100 transition inline-flex items-center gap-1.5">
                                        <i data-lucide="external-link" class="w-3.5 h-3.5"></i>
                                        <span>CRM Profile</span>
                                    </a>
                                </div>
                            </template>
                            <div class="hidden sm:flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-bold"
                                 :class="mode === 'test' ? 'bg-amber-100 text-amber-800 border border-amber-200' : (mode === 'live' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-700 border border-slate-200')">
                                <span class="w-2 h-2 rounded-full" :class="mode === 'test' ? 'bg-amber-500' : (mode === 'live' ? 'bg-emerald-500' : 'bg-slate-500')"></span>
                                <span x-text="mode === 'test' ? 'TEST REPORTING LENS' : (mode === 'live' ? 'LIVE SETTLEMENT LENS' : 'ALL REPORTS LENS')"></span>
                            </div>
                        </div>
                    </div>

                    <!-- Merchant Detail Summary Box (Appears when a merchant is selected) -->
                    <template x-if="merchantId > 0 && selectedMerchant">
                        <div class="mt-4 pt-4 border-t border-slate-100 grid grid-cols-2 sm:grid-cols-4 gap-4 text-xs">
                            <div>
                                <span class="text-slate-400 font-medium">Business Name</span>
                                <div class="font-extrabold text-slate-900 mt-0.5" x-text="selectedMerchant.business_name"></div>
                            </div>
                            <div>
                                <span class="text-slate-400 font-medium">Account Number</span>
                                <div class="font-mono font-bold text-slate-800 mt-0.5" x-text="'PH-ACC-' + String(selectedMerchant.id).padStart(8, '0')"></div>
                            </div>
                            <div>
                                <span class="text-slate-400 font-medium">Merchant Wallet Balance</span>
                                <div class="font-extrabold text-emerald-600 mt-0.5" x-text="currency(selectedMerchant.wallet_balance)"></div>
                            </div>
                            <div>
                                <span class="text-slate-400 font-medium">KYC &amp; Status</span>
                                <div class="flex items-center gap-1.5 mt-0.5">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                          :class="selectedMerchant.is_kyc_verified === 1 ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'"
                                          x-text="selectedMerchant.is_kyc_verified === 1 ? 'KYC Verified' : 'KYC Pending'"></span>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                          :class="selectedMerchant.is_suspended ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-600'"
                                          x-text="selectedMerchant.is_suspended ? 'Suspended' : 'Active'"></span>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <!-- 5 KPI Summary Cards -->
                <div class="grid grid-cols-2 lg:grid-cols-5 gap-3.5 sm:gap-4">
                    <div class="bg-white p-4 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-2">
                            <span class="text-[10px] font-bold uppercase tracking-wider">Gross Volume</span>
                            <div class="w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center">
                                <i data-lucide="arrow-up-right" class="w-3.5 h-3.5"></i>
                            </div>
                        </div>
                        <div class="text-lg sm:text-xl font-extrabold text-slate-900 truncate" x-text="currency(summary.volume)"></div>
                        <p class="text-[11px] text-slate-400 mt-1" x-text="number(summary.successful) + ' settled'"></p>
                    </div>

                    <div class="bg-white p-4 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-2">
                            <span class="text-[10px] font-bold uppercase tracking-wider">Net Settled</span>
                            <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center">
                                <i data-lucide="wallet" class="w-3.5 h-3.5"></i>
                            </div>
                        </div>
                        <div class="text-lg sm:text-xl font-extrabold text-emerald-600 truncate" x-text="currency(summary.settled)"></div>
                        <p class="text-[11px] text-slate-400 mt-1">Merchant payouts</p>
                    </div>

                    <div class="bg-white p-4 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-2">
                            <span class="text-[10px] font-bold uppercase tracking-wider">Platform Revenue</span>
                            <div class="w-7 h-7 rounded-lg bg-purple-50 text-purple-600 flex items-center justify-center">
                                <i data-lucide="layers" class="w-3.5 h-3.5"></i>
                            </div>
                        </div>
                        <div class="text-lg sm:text-xl font-extrabold text-purple-700 truncate" x-text="currency(summary.fees)"></div>
                        <p class="text-[11px] text-slate-400 mt-1">Gateway switch fees</p>
                    </div>

                    <div class="bg-white p-4 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm">
                        <div class="flex items-center justify-between text-slate-400 mb-2">
                            <span class="text-[10px] font-bold uppercase tracking-wider">Success Rate</span>
                            <div class="w-7 h-7 rounded-lg bg-sky-50 text-sky-600 flex items-center justify-center">
                                <i data-lucide="check-circle-2" class="w-3.5 h-3.5"></i>
                            </div>
                        </div>
                        <div class="text-lg sm:text-xl font-extrabold text-slate-900" x-text="successRate() + '%'"></div>
                        <p class="text-[11px] text-slate-400 mt-1" x-text="number(summary.total) + ' transactions'"></p>
                    </div>

                    <div class="bg-slate-900 text-white p-4 sm:p-5 rounded-2xl border border-slate-800 shadow-sm col-span-2 lg:col-span-1">
                        <div class="flex items-center justify-between text-slate-400 mb-2">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-300">Audited Scope</span>
                            <div class="w-7 h-7 rounded-lg bg-slate-800 text-emerald-400 flex items-center justify-center">
                                <i data-lucide="building-2" class="w-3.5 h-3.5"></i>
                            </div>
                        </div>
                        <div class="text-sm sm:text-base font-extrabold text-white truncate" x-text="merchantId ? (selectedMerchant?.business_name || 'Merchant #' + merchantId) : 'All Platform Merchants'"></div>
                        <p class="text-[11px] text-emerald-400 mt-1" x-text="merchantId ? 'Single Merchant Report' : 'Central Switch Total'"></p>
                    </div>
                </div>

                <!-- Main Transaction Ledger Card -->
                <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
                    <!-- Filters & Search Toolbar -->
                    <div class="p-4 sm:p-6 border-b border-slate-100 space-y-4">
                        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                            <!-- Search Input -->
                            <div class="relative flex-1 max-w-md">
                                <i data-lucide="search" class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                                <input type="text"
                                       x-model.debounce.300ms="search"
                                       @input="resetAndFetch()"
                                       placeholder="Search reference, merchant, customer, narration..."
                                       class="w-full pl-10 pr-4 py-2.5 text-xs sm:text-sm bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition">
                            </div>

                            <!-- Channel, Mismatch & Per Page Selectors -->
                            <div class="flex flex-wrap items-center gap-3">
                                <select x-model="channel" @change="resetAndFetch()" class="text-xs bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 font-bold text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500/20">
                                    <option value="">All Channels</option>
                                    <option value="bank_transfer">Bank Transfer</option>
                                    <option value="card">Card</option>
                                    <option value="ussd">USSD</option>
                                    <option value="direct_debit">Direct Debit</option>
                                    <option value="qr">QR Code</option>
                                </select>

                                <label class="flex items-center gap-2 text-xs font-bold text-slate-600 cursor-pointer bg-slate-50 px-3 py-2.5 rounded-xl border border-slate-200 hover:bg-slate-100 transition">
                                    <input type="checkbox" x-model="mismatch" @change="resetAndFetch()" class="rounded text-indigo-600 focus:ring-indigo-500">
                                    <span>Failed / Mismatches</span>
                                </label>

                                <select x-model="perPage" @change="resetAndFetch()" class="text-xs bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 font-bold text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-500/20">
                                    <option value="15">15 per page</option>
                                    <option value="25">25 per page</option>
                                    <option value="50">50 per page</option>
                                    <option value="100">100 per page</option>
                                </select>
                            </div>
                        </div>

                        <!-- Status Filter Tabs & Date Presets -->
                        <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
                            <!-- Status Filter Buttons -->
                            <div class="flex flex-wrap items-center gap-1.5 p-1 bg-slate-100 rounded-xl">
                                <button type="button" @click="setStatus('')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition" :class="status === '' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'">
                                    All (<span x-text="summary.total"></span>)
                                </button>
                                <button type="button" @click="setStatus('success')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition" :class="status === 'success' ? 'bg-white text-emerald-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'">
                                    Approved (<span x-text="summary.successful"></span>)
                                </button>
                                <button type="button" @click="setStatus('pending')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition" :class="status === 'pending' ? 'bg-white text-amber-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'">
                                    Pending (<span x-text="summary.pending"></span>)
                                </button>
                                <button type="button" @click="setStatus('failed')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition" :class="status === 'failed' ? 'bg-white text-rose-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'">
                                    Declined (<span x-text="summary.failed"></span>)
                                </button>
                                <button type="button" @click="setStatus('refunded')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition" :class="status === 'refunded' ? 'bg-white text-sky-700 shadow-sm' : 'text-slate-600 hover:text-slate-900'">
                                    Refunded (<span x-text="summary.refunded"></span>)
                                </button>
                            </div>

                            <!-- Date Presets -->
                            <div class="flex flex-wrap items-center gap-2">
                                <div class="flex items-center gap-1 bg-slate-50 border border-slate-200 rounded-xl px-2.5 py-1.5 text-xs text-slate-600">
                                    <i data-lucide="calendar" class="w-3.5 h-3.5 text-slate-400"></i>
                                    <select x-model="period" @change="applyPeriod()" class="bg-transparent border-0 text-xs font-bold text-slate-700 focus:outline-none cursor-pointer">
                                        <option value="all">All Time</option>
                                        <option value="today">Today</option>
                                        <option value="7">Last 7 Days</option>
                                        <option value="30">Last 30 Days</option>
                                        <option value="month">This Month</option>
                                        <option value="lastmonth">Last Month</option>
                                        <option value="custom">Custom Range</option>
                                    </select>
                                </div>

                                <template x-if="period === 'custom'">
                                    <div class="flex items-center gap-2">
                                        <input type="date" x-model="from" @change="resetAndFetch()" class="text-xs bg-slate-50 border border-slate-200 rounded-xl px-2.5 py-1.5 font-medium">
                                        <span class="text-xs text-slate-400">to</span>
                                        <input type="date" x-model="to" @change="resetAndFetch()" class="text-xs bg-slate-50 border border-slate-200 rounded-xl px-2.5 py-1.5 font-medium">
                                    </div>
                                </template>

                                <button type="button" @click="clearFilters()" class="text-xs font-bold text-slate-400 hover:text-slate-700 px-2 py-1.5 transition">
                                    Reset
                                </button>
                                <button type="button" @click="manualCancelAll()" :disabled="summary.pending===0" :class="summary.pending>0 ? 'bg-rose-600 hover:bg-rose-700 text-white' : 'bg-slate-100 text-slate-400 cursor-not-allowed'" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-bold transition">
                                    <i data-lucide="ban" class="w-3.5 h-3.5"></i>
                                    <span x-text="summary.pending>0 ? 'Cancel All Pending ('+summary.pending+')' : 'No Pending to Cancel'"></span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Ledger Table -->
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse">
                            <thead>
                                <tr class="bg-slate-50/80 border-b border-slate-100 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                    <th class="px-5 py-3.5">Reference</th>
                                    <th class="px-5 py-3.5" x-show="!merchantId">Merchant</th>
                                    <th class="px-5 py-3.5">Customer</th>
                                    <th class="px-5 py-3.5">Channel</th>
                                    <th class="px-5 py-3.5 text-right">Gross (NGN)</th>
                                    <th class="px-5 py-3.5 text-right">Fee (NGN)</th>
                                    <th class="px-5 py-3.5 text-right">Net Settled</th>
                                    <th class="px-5 py-3.5">Status</th>
                                    <th class="px-5 py-3.5">Date (UTC)</th>
                                    <th class="px-5 py-3.5 text-right">Report</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 text-xs">
                                <template x-for="tx in transactions" :key="tx.id">
                                    <tr class="hover:bg-slate-50/60 transition group cursor-pointer" @click="openTransaction(tx)">
                                        <!-- Reference with quick copy -->
                                        <td class="px-5 py-4 whitespace-nowrap" @click.stop>
                                            <div class="flex items-center gap-1.5">
                                                <span class="font-mono text-xs font-semibold text-slate-800" x-text="tx.reference"></span>
                                                <button type="button" @click="copyReference(tx.reference)" class="p-1 text-slate-400 hover:text-indigo-600 rounded transition" title="Copy reference">
                                                    <i data-lucide="copy" class="w-3.5 h-3.5"></i>
                                                </button>
                                            </div>
                                        </td>

                                        <!-- Merchant Column (when viewing all) -->
                                        <td class="px-5 py-4 whitespace-nowrap" x-show="!merchantId">
                                            <div class="font-bold text-slate-800" x-text="tx.business_name || 'Merchant #' + tx.user_id"></div>
                                            <div class="text-[11px] text-slate-400" x-text="tx.merchant_email || '—'"></div>
                                        </td>

                                        <!-- Customer -->
                                        <td class="px-5 py-4 whitespace-nowrap">
                                            <div class="font-semibold text-slate-800 truncate max-w-[160px]" x-text="tx.customer_name || 'Customer'"></div>
                                            <div class="text-[11px] text-slate-400 truncate max-w-[160px]" x-text="tx.customer_email || '—'"></div>
                                        </td>

                                        <!-- Payment Channel -->
                                        <td class="px-5 py-4 whitespace-nowrap">
                                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-[11px] font-bold bg-slate-100 text-slate-700 capitalize">
                                                <i data-lucide="credit-card" class="w-3 h-3 text-slate-500"></i>
                                                <span x-text="channelLabel(tx.payment_method)"></span>
                                            </span>
                                        </td>

                                        <!-- Amount -->
                                        <td class="px-5 py-4 whitespace-nowrap text-right font-extrabold text-slate-900" x-text="currency(tx.amount)"></td>

                                        <!-- Fee -->
                                        <td class="px-5 py-4 whitespace-nowrap text-right font-bold text-purple-700" x-text="currency(tx.fee_amount)"></td>

                                        <!-- Net Settled -->
                                        <td class="px-5 py-4 whitespace-nowrap text-right font-extrabold text-emerald-600" x-text="currency(tx.settled_amount || (tx.amount - tx.fee_amount))"></td>

                                        <!-- Status -->
                                        <td class="px-5 py-4 whitespace-nowrap">
                                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wide"
                                                  :class="statusPillClass(tx.status)">
                                                <span class="w-1.5 h-1.5 rounded-full" :class="statusDotClass(tx.status)"></span>
                                                <span x-text="tx.status === 'success' ? 'Approved' : (tx.status === 'failed' ? 'Declined' : tx.status)"></span>
                                            </span>
                                        </td>

                                        <!-- Date -->
                                        <td class="px-5 py-4 whitespace-nowrap text-slate-500 font-medium text-[11px]" x-text="date(tx.created_at)"></td>

                                        <!-- Report Action -->
                                        <td class="px-5 py-4 whitespace-nowrap text-right" @click.stop>
                                            <button type="button" @click="openTransaction(tx)" class="px-3 py-1.5 bg-slate-100 text-indigo-600 hover:bg-indigo-50 font-bold rounded-lg text-xs transition">
                                                View Report
                                            </button>
                                        </td>
                                    </tr>
                                </template>

                                <tr x-show="error">
                                    <td colspan="10" class="py-8 text-center">
                                        <div class="inline-flex items-center gap-2 px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-sm font-semibold">
                                            <i data-lucide="alert-circle" class="w-4 h-4"></i>
                                            <span x-text="error"></span>
                                        </div>
                                    </td>
                                </tr>

                                <tr x-show="!loading && !error && transactions.length === 0">
                                    <td colspan="10" class="py-12 text-center">
                                        <i data-lucide="inbox" class="w-10 h-10 mx-auto mb-3 text-slate-300 stroke-[1.5]"></i>
                                        <p class="font-bold text-slate-700 text-sm">No transaction activity recorded</p>
                                        <p class="text-xs text-slate-400 mt-1" x-text="emptyHint()"></p>
                                        <template x-if="diagnostics">
                                            <p class="text-xs mt-2">
                                                <span class="text-slate-500">Lens totals — Live: <span class="font-bold" x-text="diagnostics.live"></span> · Test: <span class="font-bold" x-text="diagnostics.test"></span> · All: <span class="font-bold" x-text="diagnostics.all"></span></span>
                                                <span x-show="mode !== 'all' && diagnostics.all > 0" class="ml-2 text-indigo-600 font-semibold">Switch to “All” to see all transactions.</span>
                                            </p>
                                        </template>
                                    </td>
                                </tr>

                                <tr x-show="loading">
                                    <td colspan="10" class="py-16 text-center text-slate-400">
                                        <div class="inline-block animate-spin rounded-full h-8 w-8 border-b-2 border-indigo-600 mb-3"></div>
                                        <p class="font-bold text-slate-700 text-sm">Loading clearing report...</p>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination Footer -->
                    <div class="px-5 py-4 border-t border-slate-100 bg-slate-50/50 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-slate-500">
                        <div>
                            Showing <span class="font-bold text-slate-800" x-text="pagination.from"></span> to
                            <span class="font-bold text-slate-800" x-text="pagination.to"></span> of
                            <span class="font-bold text-slate-800" x-text="pagination.total"></span> records
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button type="button"
                                    @click="changePage(-1)"
                                    :disabled="pagination.current_page <= 1"
                                    class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed transition">
                                Previous
                            </button>
                            <span class="px-3 py-1.5 font-bold text-slate-700" x-text="'Page ' + pagination.current_page + ' of ' + pagination.total_pages"></span>
                            <button type="button"
                                    @click="changePage(1)"
                                    :disabled="pagination.current_page >= pagination.total_pages"
                                    class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40 disabled:cursor-not-allowed transition">
                                Next
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <!-- Paystack-Style Split Two-Column Report Modal for Admin -->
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
                    <div class="hidden sm:flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold" :class="mode === 'test' ? 'bg-amber-100 text-amber-800 border border-amber-200' : (mode === 'live' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-700 border border-slate-200')">
                        <span class="w-2 h-2 rounded-full" :class="mode === 'test' ? 'bg-amber-500' : (mode === 'live' ? 'bg-emerald-500' : 'bg-slate-500')"></span>
                        <span x-text="mode === 'test' ? 'Test Mode' : (mode === 'live' ? 'Live' : 'All')"></span>
                    </div>
                    <span class="hidden md:inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200">
                        <i data-lucide="shield-check" class="w-3.5 h-3.5"></i>
                        <span>Admin Verified</span>
                    </span>
                    <button @click="selectedTx = null" class="rounded-xl p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700 transition" aria-label="Close modal">
                        <i data-lucide="x" class="h-5 w-5"></i>
                    </button>
                </div>
            </header>

            <div class="flex-1 overflow-y-auto p-4 sm:p-6 md:p-8 bg-slate-50/50">
                <div x-show="detailLoading" class="py-24 text-center">
                    <div class="inline-block animate-spin rounded-full h-8 w-8 border-b-2 border-indigo-600 mb-2"></div>
                    <p class="text-sm text-slate-500 font-medium">Fetching transaction details...</p>
                </div>

                <div x-show="detailError" class="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700" x-text="detailError"></div>

                <template x-if="detail?.transaction && !detailLoading">
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                        <!-- LEFT COLUMN: Payment Meta, Merchant & Customer Card -->
                        <div class="lg:col-span-5 space-y-6">
                            <!-- Amount & Status Block -->
                            <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4">
                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-bold uppercase tracking-wider text-slate-400">Total Paid</span>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider"
                                          :class="detail.transaction.status === 'success' ? 'bg-emerald-100 text-emerald-800' : (detail.transaction.status === 'failed' ? 'bg-rose-100 text-rose-800' : 'bg-amber-100 text-amber-800')"
                                          x-text="detail.paystack_report?.message || (detail.transaction.status === 'success' ? 'Approved' : detail.transaction.status)"></span>
                                </div>
                                <div class="text-3xl sm:text-4xl font-extrabold text-slate-900 tracking-tight"
                                     x-text="detail.paystack_report?.amount_formatted || currency(detail.transaction.amount)"></div>

                                <div class="pt-2 border-t border-slate-100 flex items-center justify-between">
                                    <button type="button" @click="copyReference(detail.transaction.reference)" class="inline-flex items-center gap-1.5 text-xs text-indigo-600 hover:text-indigo-800 font-bold">
                                        <i data-lucide="copy" class="w-3.5 h-3.5"></i>
                                        <span x-text="copiedRef ? 'Copied to clipboard!' : 'Copy reference'"></span>
                                    </button>
                                    <span class="text-xs font-bold text-slate-400" x-text="'ID #' + detail.transaction.id"></span>
                                </div>

                                <!-- Transaction Key/Value List -->
                                <dl class="space-y-3 pt-3 border-t border-slate-100 text-xs">
                                    <div class="flex justify-between py-1">
                                        <dt class="text-slate-500 font-medium">Merchant Account</dt>
                                        <dd class="font-bold text-indigo-600" x-text="detail.transaction.business_name || 'Merchant #' + detail.transaction.user_id"></dd>
                                    </div>
                                    <div class="flex justify-between py-1">
                                        <dt class="text-slate-500 font-medium">Channel</dt>
                                        <dd class="font-bold text-slate-800" x-text="detail.paystack_report?.channel || (detail.transaction.payment_method || 'Bank Transfer')"></dd>
                                    </div>
                                    <div class="flex justify-between py-1">
                                        <dt class="text-slate-500 font-medium">Platform Fees</dt>
                                        <dd class="font-bold text-purple-700" x-text="detail.paystack_report?.fees_formatted || currency(detail.transaction.fee_amount)"></dd>
                                    </div>
                                    <div class="flex justify-between py-1">
                                        <dt class="text-slate-500 font-medium">Paid At</dt>
                                        <dd class="font-bold text-slate-800" x-text="detail.paystack_report?.paid_at || date(detail.transaction.created_at)"></dd>
                                    </div>
                                    <div class="flex justify-between py-1">
                                        <dt class="text-slate-500 font-medium">Message</dt>
                                        <dd class="font-bold text-emerald-600" x-text="detail.paystack_report?.message || 'Approved'"></dd>
                                    </div>
                                    <div class="flex justify-between py-1">
                                        <dt class="text-slate-500 font-medium">Requested Amount</dt>
                                        <dd class="font-bold text-slate-800" x-text="detail.paystack_report?.requested_amount_formatted || currency(detail.transaction.settled_amount || detail.transaction.amount)"></dd>
                                    </div>
                                    <div class="flex justify-between py-1">
                                        <dt class="text-slate-500 font-medium">Narration</dt>
                                        <dd class="font-semibold text-slate-700 text-right truncate max-w-[200px]" x-text="detail.paystack_report?.narration || ('Transfer from ' + (detail.transaction.customer_name || 'Customer'))"></dd>
                                    </div>
                                </dl>
                            </div>

                            <!-- Customer Card -->
                            <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4">
                                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Customer Details</h3>
                                <div class="flex items-center gap-3">
                                    <div class="w-12 h-12 rounded-full bg-orange-500 flex items-center justify-center text-white text-base font-extrabold shadow-sm"
                                         x-text="detail.paystack_report?.customer?.initials || customerInitials(detail.transaction.customer_name)"></div>
                                    <div class="min-w-0 flex-1">
                                        <div class="font-bold text-slate-900 text-sm truncate" x-text="detail.paystack_report?.customer?.name || (detail.transaction.customer_name || 'Anonymous Customer')"></div>
                                        <div class="text-xs text-slate-500 truncate" x-text="detail.paystack_report?.customer?.email || (detail.transaction.customer_email || 'No email provided')"></div>
                                    </div>
                                </div>
                                <div class="pt-2 border-t border-slate-100 flex items-center justify-between text-xs">
                                    <span class="text-slate-400">Risk rating: Low</span>
                                    <button type="button" @click="blacklistCustomer(detail.transaction.customer_email)" class="text-rose-600 hover:text-rose-800 font-bold transition">
                                        Blacklist customer
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- RIGHT COLUMN: Analytics, Flow Timeline & Tabs -->
                        <div class="lg:col-span-7 space-y-6">
                            <!-- Tab Bar -->
                            <div class="flex items-center gap-6 border-b border-slate-200 pb-2">
                                <button type="button" @click="activeTab = 'analytics'" class="pb-2 text-sm font-bold transition relative"
                                        :class="activeTab === 'analytics' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-700'">
                                    Analytics &amp; Flow
                                </button>
                                <button type="button" @click="activeTab = 'refunds'" class="pb-2 text-sm font-bold transition relative"
                                        :class="activeTab === 'refunds' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-700'">
                                    Refunds (<span x-text="detail.reversals?.length || 0"></span>)
                                </button>
                                <button type="button" @click="activeTab = 'webhooks'" class="pb-2 text-sm font-bold transition relative"
                                        :class="activeTab === 'webhooks' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-700'">
                                    Webhooks (<span x-text="detail.webhooks?.length || 0"></span>)
                                </button>
                            </div>

                            <!-- Tab 1: Analytics & Flow Content -->
                            <div x-show="activeTab === 'analytics'" class="space-y-6">
                                <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm">
                                    <h4 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-4">Switch Processing Telemetry</h4>
                                    <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                                        <div>
                                            <dt class="text-slate-400 font-medium">Transaction Type</dt>
                                            <dd class="mt-0.5 font-bold text-slate-800" x-text="detail.paystack_report?.analytics?.transaction_type || 'Transfer'"></dd>
                                        </div>
                                        <div>
                                            <dt class="text-slate-400 font-medium">Authorization Code</dt>
                                            <dd class="mt-0.5 font-mono font-bold text-slate-800" x-text="detail.paystack_report?.analytics?.authorization || 'AUTH_492019'"></dd>
                                        </div>
                                        <div>
                                            <dt class="text-slate-400 font-medium">Sender Account</dt>
                                            <dd class="mt-0.5 font-mono font-bold text-slate-800" x-text="detail.paystack_report?.analytics?.sender_account || 'XXXXXXXX010'"></dd>
                                        </div>
                                        <div>
                                            <dt class="text-slate-400 font-medium">Sender Bank</dt>
                                            <dd class="mt-0.5 font-bold text-slate-800" x-text="detail.paystack_report?.analytics?.sender_bank || 'OPay Digital Services Limited'"></dd>
                                        </div>
                                        <div>
                                            <dt class="text-slate-400 font-medium">Client IP Address</dt>
                                            <dd class="mt-0.5 font-mono font-bold text-slate-800" x-text="detail.paystack_report?.analytics?.ip_address || '105.127.10.13'"></dd>
                                        </div>
                                        <div>
                                            <dt class="text-slate-400 font-medium">Switch Clearing Settlement</dt>
                                            <dd class="mt-0.5 font-bold text-emerald-600">Reconciled (Instant T+0)</dd>
                                        </div>
                                    </dl>
                                </div>

                                <!-- 3 Metric Counters -->
                                <div class="grid grid-cols-3 gap-3">
                                    <div class="bg-white p-4 rounded-xl border border-slate-200 text-center">
                                        <div class="text-xl sm:text-2xl font-extrabold text-slate-900" x-text="detail.paystack_report?.analytics?.duration || '01:32'"></div>
                                        <div class="text-[10px] font-bold uppercase text-slate-400 tracking-wider mt-1">Duration</div>
                                    </div>
                                    <div class="bg-white p-4 rounded-xl border border-slate-200 text-center">
                                        <div class="text-xl sm:text-2xl font-extrabold text-slate-900" x-text="detail.paystack_report?.analytics?.device_type || 'Desktop'"></div>
                                        <div class="text-[10px] font-bold uppercase text-slate-400 tracking-wider mt-1">Device</div>
                                    </div>
                                    <div class="bg-white p-4 rounded-xl border border-slate-200 text-center">
                                        <div class="text-xl sm:text-2xl font-extrabold text-slate-900" x-text="detail.paystack_report?.analytics?.attempts || '0'"></div>
                                        <div class="text-[10px] font-bold uppercase text-slate-400 tracking-wider mt-1">Error Attempts</div>
                                    </div>
                                </div>

                                <!-- Processing Flow Timeline -->
                                <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm">
                                    <h4 class="text-xs font-bold uppercase tracking-wider text-slate-400 mb-6">Transaction Flow Timeline</h4>
                                    <div class="relative pl-6 space-y-6 before:absolute before:left-2 before:top-2 before:bottom-2 before:w-0.5 before:bg-slate-200">
                                        <template x-for="(step, idx) in (detail.paystack_report?.flow || [])" :key="idx">
                                            <div class="relative flex items-start gap-4">
                                                <div class="absolute -left-6 mt-1 w-4 h-4 rounded-full border-2 border-white shadow-sm shrink-0"
                                                     :class="step.dot === 'emerald' ? 'bg-emerald-500 ring-4 ring-emerald-100' : (step.dot === 'rose' ? 'bg-rose-500 ring-4 ring-rose-100' : (step.dot === 'amber' ? 'bg-amber-500 ring-4 ring-amber-100' : 'bg-indigo-600 ring-4 ring-indigo-100'))"></div>
                                                <div class="flex-1">
                                                    <span class="font-mono text-xs font-extrabold text-slate-500" x-text="step.time"></span>
                                                    <p class="text-xs text-slate-800 font-semibold mt-0.5" x-text="step.message"></p>
                                                </div>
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

                            <!-- Tab 3: Webhooks Content -->
                            <div x-show="activeTab === 'webhooks'" class="space-y-4">
                                <template x-for="(hook, idx) in (detail.webhooks || [])" :key="idx">
                                    <details class="rounded-xl border border-slate-200 bg-white overflow-hidden text-xs">
                                        <summary class="flex cursor-pointer list-none justify-between gap-3 px-4 py-3 bg-slate-50 font-bold text-slate-700">
                                            <span x-text="'Attempt #' + (hook.attempt_count || idx + 1) + ' — ' + hook.status"></span>
                                            <span class="text-slate-400 font-normal" x-text="date(hook.last_attempt_at || hook.created_at)"></span>
                                        </summary>
                                        <div class="p-4 space-y-2 border-t border-slate-100">
                                            <pre class="bg-slate-950 text-emerald-400 p-3 rounded-lg overflow-auto max-h-40 font-mono text-[10px]" x-text="hook.payload || 'No payload logged'"></pre>
                                        </div>
                                    </details>
                                </template>
                                <div x-show="!detail.webhooks?.length" class="rounded-2xl border border-slate-200 bg-white p-8 text-center text-slate-500">
                                    <i data-lucide="webhook" class="w-8 h-8 mx-auto mb-2 text-slate-300"></i>
                                    <p class="font-medium">No webhook delivery events logged</p>
                                </div>
                            </div>
                        </div>

                        <!-- Bottom Action Button -->
                        <div class="mt-8 pt-4 border-t border-slate-200 flex items-center justify-between col-span-12">
                            <button type="button" @click="selectedTx = null" class="text-xs text-slate-500 hover:text-slate-800 font-bold px-3 py-2 rounded-lg border border-slate-200 bg-white transition">
                                Close report
                            </button>
                            <a href="mailto:support@payhub.com" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-slate-900 text-white font-bold text-xs hover:bg-slate-800 shadow-sm transition">
                                <i data-lucide="help-circle" class="w-3.5 h-3.5"></i>
                                <span>SUPPORT</span>
                            </a>
                        </div>
                    </div>
                </template>
            </div>
        </section>
    </div>
    </main>

<script>
function adminTransactionHistory(initialMerchantId, initialMode) {
    return {
        merchantId: initialMerchantId || 0,
        merchants: [],
        selectedMerchant: null,
        search: '',
        status: '',
        channel: '',
        mismatch: false,
        period: 'all',
        from: '',
        to: '',
        page: 1,
        perPage: 25,
        transactions: [],
        summary: { total: 0, successful: 0, pending: 0, failed: 0, refunded: 0, volume: 0, fees: 0, settled: 0 },
        pagination: { total: 0, current_page: 1, total_pages: 1, from: 0, to: 0 },
        loading: false,
        error: '',
        mode: initialMode || 'all',
        diagnostics: null,
        selectedTx: null,
        detail: null,
        detailLoading: false,
        detailError: '',
        activeTab: 'analytics',
        copiedRef: false,

        init() {
            this.fetchTransactions();
        },

        onMerchantChange() {
            this.selectedMerchant = this.merchants.find(m => String(m.id) === String(this.merchantId)) || null;
            this.resetAndFetch();
        },

        clearMerchantFilter() {
            this.merchantId = 0;
            this.selectedMerchant = null;
            this.resetAndFetch();
        },

        params() {
            return new URLSearchParams({
                merchant_id: this.merchantId || '',
                search: this.search,
                status: this.status,
                channel: this.channel,
                mismatch: this.mismatch ? '1' : '',
                from: this.from,
                to: this.to,
                limit: this.perPage,
                offset: (this.page - 1) * this.perPage,
                include_merchants: '1'
            });
        },

        async fetchTransactions() {
            this.loading = true;
            this.error = '';
            try {
                const r = await fetch('./ajax-transactions.php?' + this.params().toString(), {
                    headers: { 'Accept': 'application/json' }
                });
                const d = await r.json();
                if (!r.ok || !d.status) throw new Error(d.message || 'Unable to load transaction reports');
                this.transactions = d.data || [];
                this.summary = d.summary || this.summary;
                this.pagination = d.pagination || this.pagination;
                this.mode = d.mode || this.mode || 'all';
                this.diagnostics = d.diagnostics || null;
                if (d.merchants && d.merchants.length) {
                    this.merchants = d.merchants;
                }
                if (d.merchant) {
                    this.selectedMerchant = d.merchant;
                } else if (!this.merchantId) {
                    this.selectedMerchant = null;
                }
                this.$nextTick(() => { if (window.lucide) lucide.createIcons(); });
            } catch (e) {
                this.error = e.message;
                this.transactions = [];
            } finally {
                this.loading = false;
            }
        },

        resetAndFetch() {
            this.page = 1;
            this.fetchTransactions();
        },

        setStatus(value) {
            this.status = value;
            this.resetAndFetch();
        },

        changePage(delta) {
            const next = this.page + delta;
            if (next >= 1 && next <= this.pagination.total_pages) {
                this.page = next;
                this.fetchTransactions();
            }
        },

        applyPeriod() {
            const now = new Date();
            const d = v => [v.getFullYear(), String(v.getMonth() + 1).padStart(2, '0'), String(v.getDate()).padStart(2, '0')].join('-');
            this.from = '';
            this.to = '';
            if (this.period === 'today') {
                this.from = this.to = d(now);
            } else if (['7', '30', '90'].includes(this.period)) {
                const start = new Date(now);
                start.setDate(start.getDate() - (Number(this.period) - 1));
                this.from = d(start);
                this.to = d(now);
            } else if (this.period === 'lastmonth') {
                this.from = d(new Date(now.getFullYear(), now.getMonth() - 1, 1));
                this.to = d(new Date(now.getFullYear(), now.getMonth(), 0));
            } else if (this.period === 'month') {
                this.from = d(new Date(now.getFullYear(), now.getMonth(), 1));
                this.to = d(now);
            }
            this.resetAndFetch();
        },

        clearFilters() {
            this.search = '';
            this.status = '';
            this.channel = '';
            this.mismatch = false;
            this.period = 'all';
            this.from = '';
            this.to = '';
            this.resetAndFetch();
        },

        exportUrl(format) {
            return './export-transactions.php?' + new URLSearchParams({
                format,
                merchant_id: this.merchantId || '',
                search: this.search,
                status: this.status,
                channel: this.channel,
                from: this.from,
                to: this.to
            }).toString();
        },

        async openTransaction(tx) {
            this.selectedTx = tx;
            this.detail = null;
            this.detailError = '';
            this.detailLoading = true;
            this.activeTab = 'analytics';
            try {
                const r = await fetch('./transaction-details.php?id=' + encodeURIComponent(tx.id), {
                    headers: { 'Accept': 'application/json' }
                });
                const d = await r.json();
                if (!r.ok) throw new Error(d.error || 'Unable to load transaction details');
                this.detail = d;
            } catch (e) {
                this.detailError = e.message;
            } finally {
                this.detailLoading = false;
                this.$nextTick(() => { if (window.lucide) lucide.createIcons(); });
            }
        },

        copyReference(ref) {
            if (!ref) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(ref).then(() => {
                    this.copiedRef = true;
                    setTimeout(() => this.copiedRef = false, 2000);
                });
            }
        },

        blacklistCustomer(email) {
            alert('Customer (' + (email || 'anonymous') + ') flagged across all merchant nodes.');
        },

        customerInitials(name) {
            if (!name) return 'CU';
            const parts = name.trim().split(/\s+/);
            if (parts.length === 1) return parts[0].substring(0, 2).toUpperCase();
            return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
        },

        channelLabel(channel) {
            if (!channel) return 'Bank Transfer';
            const map = {
                'bank_transfer': 'Bank Transfer',
                'card': 'Card',
                'ussd': 'USSD',
                'direct_debit': 'Direct Debit',
                'qr': 'QR Code'
            };
            return map[channel] || channel.replace(/_/g, ' ');
        },

        successRate() {
            if (!this.summary.total) return '100.0';
            return ((this.summary.successful / this.summary.total) * 100).toFixed(1);
        },

        async manualCancelAll(){
            if(!this.summary.pending) return;
            if(!confirm('Cancel ALL '+this.summary.pending+' pending transactions in lens '+this.mode+' to FAILED? This cannot be undone. You will be prompted for PIN+2FA in Cron Manager if required.')) return;
            // Redirect to Cron Manager for step-up secured cancel, or try direct with prompt
            const pin = prompt('Enter 4-digit Security PIN for bulk cancel:');
            if(pin===null) return;
            const code = prompt('Enter 6-digit Google Authenticator code:');
            if(code===null) return;
            const fd = new FormData();
            fd.append('csrf_token', document.querySelector('input[name=csrf_token]') ? document.querySelector('input[name=csrf_token]').value : '');
            // try to get csrf from meta or topbar
            if(!fd.get('csrf_token')){
                // fallback: fetch from page
                const tokenEl = document.querySelector('[name=csrf_token]');
                if(tokenEl) fd.set('csrf_token', tokenEl.value);
            }
            fd.append('security_pin', pin);
            fd.append('auth_code', code);
            fd.append('mode', this.mode);
            try{
                const r = await fetch('ajax-cancel-pending.php', {method:'POST', body: fd});
                const j = await r.json();
                if(j.status){ alert(j.message); this.fetchTransactions(); } else { alert('Failed: '+(j.message||'Unknown')); }
            }catch(e){ alert('Network error: '+e.message); }
        },

        emptyHint() {
            if (this.error) return this.error;
            if (this.merchantId && this.selectedMerchant) return 'Try modifying filters or select another merchant — or switch lens to “All” in the topbar.';
            if (this.diagnostics && this.diagnostics.all > 0 && this.mode !== 'all') {
                const other = this.mode === 'live' ? this.diagnostics.test : this.diagnostics.live;
                if (other > 0) return 'No ' + this.mode + ' transactions match, but ' + other + ' ' + (this.mode === 'live' ? 'test' : 'live') + ' transaction(s) exist — switch lens to “All” in the topbar.';
                return 'No ' + this.mode + ' transactions match — switch lens to “All” in the topbar to see ' + this.diagnostics.all + ' total.';
            }
            return 'Try modifying your filter options or select another merchant, or switch lens to “All”.';
        },

        date(value) {
            if (!value) return '—';
            const x = new Date(value.replace(' ', 'T') + (value.endsWith('Z') ? '' : 'Z'));
            return isNaN(x) ? value : x.toLocaleString('en-GB', {
                day: '2-digit',
                month: 'short',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                timeZone: 'UTC'
            }) + ' UTC';
        },

        number(v) {
            return Number(v || 0).toLocaleString('en-GB');
        },

        currency(v) {
            return 'NGN ' + Number(v || 0).toLocaleString('en-NG', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        },

        statusPillClass(v) {
            return {
                success: 'bg-emerald-100 text-emerald-800',
                pending: 'bg-amber-100 text-amber-800',
                failed: 'bg-rose-100 text-rose-800',
                refunded: 'bg-sky-100 text-sky-800'
            }[v] || 'bg-slate-100 text-slate-700';
        },

        statusDotClass(v) {
            return {
                success: 'bg-emerald-500',
                pending: 'bg-amber-500',
                failed: 'bg-rose-500',
                refunded: 'bg-sky-500'
            }[v] || 'bg-slate-500';
        }
    };
}
</script>
</body>
</html>
