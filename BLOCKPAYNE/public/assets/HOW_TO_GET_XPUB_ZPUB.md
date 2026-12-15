# Reference Note: How to Get Your xpub / zpub

## What They Are
- **Extended Public Key (xpub / zpub)**: A master "watch-only" public key used by Bitcoin and UTXO-based wallets to generate unlimited receiving addresses and track incoming balances without exposing your private spending keys.
- **zpub vs. xpub**: Choose **zpub** whenever possible—it generates modern Native SegWit (`bc1q...`) addresses with lower transaction fees. Use **xpub** only if your payment tool or tracker does not support zpub (it generates Legacy `1...` addresses).
- **Important Limitation**: Centralized exchanges (like Bybit, Binance, Coinbase, KuCoin) do **not** provide xpub or zpub keys, and tokens like USDT on Tron/Ethereum do not use them (they use static account addresses). You must use a non-custodial (self-custody) wallet.

---

## Step-by-Step Export Instructions

### 1. Exodus (Desktop Only)
1. Open your Bitcoin wallet in Exodus Desktop.
2. Click the three dots (**...**) in the top-right corner.
3. Select **Export XPub**.
4. Open the `exodus-exports` folder created on your desktop and copy the `zpub` or `xpub` from the `.txt` file.
5. Official Guide: [Exodus Knowledge Base on Exporting xpub or zpub](https://www.exodus.com/support/en/articles/8598696-how-do-i-export-my-xpub-or-zpub)
6. Video Tutorial: [Watch: How to Export xPub from Exodus Desktop](https://www.youtube.com/results?search_query=how+to+export+xpub+from+exodus+desktop)

### 2. Sparrow Wallet (Desktop)
1. Open your Bitcoin wallet in Sparrow.
2. Go to **Settings** in the left sidebar.
3. Copy the **zpub** or **xpub** directly from the **Script Policy / Keystore** section.
4. Video Tutorial: [Watch: Sparrow Wallet xpub and Keystore Export Guide](https://www.youtube.com/results?search_query=sparrow+wallet+export+xpub)

### 3. BlueWallet (Mobile)
1. Open your Bitcoin wallet on BlueWallet mobile app.
2. Tap the three dots (**...**) in the top-right corner.
3. Tap **Show Wallet XPUB** to view or copy your key.
4. Video Tutorial: [Watch: BlueWallet Mobile How to Find Your xpub](https://www.youtube.com/results?search_query=bluewallet+show+wallet+xpub)

### 4. Ledger (Hardware Wallet)
1. Open your Bitcoin account in Ledger Live.
2. Click the wrench icon (**Edit Account**).
3. Open **Advanced Logs**.
4. Copy the `"xpub..."` string inside the quotation marks.
5. Official Guide: [Ledger Support: Exporting your xpub](https://support.ledger.com/article/4404388633489-zd)
6. Video Tutorial: [Watch: How to Find Your Ledger Bitcoin xpub](https://www.youtube.com/results?search_query=how+to+find+ledger+bitcoin+xpub)

### 5. Electrum (Desktop)
1. Open your Bitcoin wallet in Electrum.
2. Click **Wallet** in the top menu bar.
3. Select **Information** and copy your **Master Public Key**.
4. Video Tutorial: [Watch: Electrum Master Public Key xpub Guide](https://www.youtube.com/results?search_query=electrum+master+public+key+xpub)

---

## Security & Privacy Checklist
- **Safe to share with tools**: Anyone with your xpub/zpub can generate receiving addresses and view your incoming transaction history, but they **cannot spend or move your funds**.
- **NEVER type your 12/24-word seed phrase** into online converters to derive an xpub—always export it directly from a trusted wallet app.
- **Pure Watch-Only**: BlockPayne only requires watch-only public keys. Your private keys never leave your custody.

---

## Where We Recommend Getting Yours
If you want the fastest, most straightforward setup, we recommend starting with **Exodus Desktop**:
- **Why choose Exodus Desktop**: One click exports both your xpub and zpub into a clean text file, and it works seamlessly with payment processors and portfolio trackers.
- **When to pick a different wallet**:
  - Choose **BlueWallet** if you only have a smartphone and do not have access to a desktop computer (Exodus Mobile cannot export xpub/zpub keys).
  - Choose **Sparrow Wallet** or a **Ledger hardware wallet** if you plan to receive large business payments and want advanced coin control or offline cold-storage security.

---

## General Overview & Additional Wallets
For a broader overview of other supported wallets, check out:
- [Coinpanda's Guide on Exporting xpub, ypub, and zpub Keys](https://help.coinpanda.io/en/articles/5512014-how-to-export-xpub-ypub-zpub-addresses-from-hd-wallets)
- [Video: What is an xpub, ypub, and zpub? (Visual Explanation)](https://www.youtube.com/results?search_query=what+is+xpub+ypub+zpub+bitcoin+explained)
