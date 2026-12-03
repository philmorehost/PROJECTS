<?php
/**
 * Automated Worldwide Festive Celebrations — Bespoke Cultural 3D Designs
 *
 * Provides handcrafted glossy 3D SVG artwork, themed color systems, interactive
 * Gift Pack showcases (design_2), Celebration Vaults (design_3), and Cultural
 * Garland Overlays (design_1) for all 10 remaining global festivals:
 *   - nigeria_independence, ramadan, eid_fitr, easter, africa_day,
 *   - eid_adha, independence_midyear, diwali, thanksgiving, hanukkah
 */

if (!function_exists('bc_festive_bespoke_slugs')) {
    function bc_festive_bespoke_slugs() {
        return array(
            'nigeria_independence',
            'ramadan',
            'eid_fitr',
            'easter',
            'africa_day',
            'eid_adha',
            'independence_midyear',
            'diwali',
            'thanksgiving',
            'hanukkah',
        );
    }
}

if (!function_exists('bc_festive_is_bespoke_slug')) {
    function bc_festive_is_bespoke_slug($slug) {
        return in_array((string)$slug, bc_festive_bespoke_slugs(), true);
    }
}

if (!function_exists('bc_festive_brand_upper')) {
    function bc_festive_brand_upper($fallback = 'CELEBRATE') {
        $site_brand = '';
        if (function_exists('bc_public_site_profile')) {
            $prof = bc_public_site_profile();
            if (!empty($prof['site_title'])) {
                $site_brand = (string)$prof['site_title'];
            }
        }
        if ($site_brand === '' && !empty($_SERVER['HTTP_HOST'])) {
            $host = preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST']);
            $parts = explode('.', $host);
            $site_brand = ucfirst((string)($parts[0] ?: $fallback));
        }
        if ($site_brand === '') {
            $site_brand = $fallback;
        }
        $brand_upper = strtoupper(preg_replace('/[^A-Za-z0-9 &]/', '', $site_brand));
        return $brand_upper !== '' ? $brand_upper : strtoupper($fallback);
    }
}

if (!function_exists('bc_festive_bespoke_spec')) {
    function bc_festive_bespoke_spec($slug) {
        $specs = array(
            'nigeria_independence' => array(
                'd1' => array(
                    'badge' => 'Nigeria @ Independence • Oct 1',
                    'charm' => 'flag_ng',
                    'garland_colors' => array('#008751', '#ffffff', '#10b981', '#fbbf24'),
                    'glow_labels' => array('Emerald Sheen', 'Green-White Pulse', 'Midnight Naija'),
                    'burst_label' => 'Naija Confetti',
                    'tip' => 'Click anywhere for green-white-gold Independence sparkles',
                ),
                'd2' => array(
                    'badge' => '🇳🇬 Nigeria Independence • Oct 1 Special',
                    'pill_off' => 'UP TO 30% OFF NAIJA PACKS',
                    'title_pre' => 'Celebrate Freedom with ',
                    'title_hi' => 'Nigeria Independence Gift Packs.',
                    'sub' => 'Glossy green-white-gold digital hampers: bundle Airtime, Data, Power, Cable & Global Transfers with instant cashback.',
                    'right_eyebrow' => '3D Independence Flag & Gift Showcase',
                    'right_title' => 'Green-White-Gold Freedom Hamper',
                    'right_pill' => 'Oct 1 Instant Pack',
                    'sb_top' => 'OCT 1',
                    'sb_mid' => '30%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'INDEPENDENCE GIFT HAMPER 🇳🇬',
                    'guarantees' => array(
                        array('100% Instant', 'Naija Network Delivery'),
                        array('Green-White Bonus', 'Zero Hidden FX Fees'),
                        array('Oct 1 Keepsake', 'Custom Freedom Card'),
                    ),
                    'promos' => array(
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 30% OFF', 'title' => 'Naija Data & Airtime Packs', 'sub' => 'MTN, Airtel, Glo, 9mobile'),
                        array('href' => '/services/gift-cards.php', 'tag' => '25% OFF FX FEE', 'title' => 'Diaspora Gift Cards', 'sub' => 'Apple, Amazon, Steam, Uber'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO SERVICE FEE', 'title' => 'PHCN Power & Cable TV', 'sub' => 'DStv, GOtv, Ikeja, Eko'),
                        array('href' => '/web/Dashboard.php', 'tag' => 'FREE ISSUE', 'title' => 'Green-White Virtual Card', 'sub' => 'Spend NGN & USD Globally'),
                    ),
                    'default_tier' => 'luxury',
                    'tiers' => array(
                        'starter' => array(
                            'label' => 'Naija Starter',
                            'badge' => '-20%',
                            'badgeTone' => 'emerald',
                            'name' => 'Green-White Starter Independence Pack',
                            'price' => '₦9,600',
                            'was' => '₦12,000',
                            'save' => 'Save ₦2,400',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '📶', 'title' => '15GB Naija Data + ₦2,000 Airtime', 'sub' => 'Instant credit across MTN, Airtel, Glo & 9mobile', 'price' => '₦4,800', 'was' => '₦6,000', 'off' => '-20%'),
                                array('icon' => '⚡', 'title' => 'Zero-Fee PHCN Token Voucher', 'sub' => 'Instant prepaid meter token with zero convenience charge', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                                array('icon' => '🎁', 'title' => 'Independence E-Card + ₦400 Cashback', 'sub' => 'Green-white celebratory card & instant wallet credit', 'price' => '₦1,600', 'was' => '₦2,000', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => '⚡ Data', 'off' => '-20%', 'title' => '15GB + Airtime', 'sub' => 'All NG Networks', 'tone' => 'primary'),
                                array('tag' => 'Power', 'off' => '0 Fee', 'title' => 'Meter Token', 'sub' => 'Instant Delivery', 'tone' => 'dark'),
                                array('tag' => 'Oct 1 Gift', 'off' => '+₦400', 'title' => 'Naija E-Card', 'sub' => 'Cashback Bonus', 'tone' => 'accent'),
                            ),
                        ),
                        'luxury' => array(
                            'label' => 'Green-White Luxury',
                            'badge' => '-30%',
                            'badgeTone' => 'gold',
                            'name' => 'Oct 1 Green-White Luxury Gift Box',
                            'price' => '₦21,000',
                            'was' => '₦30,000',
                            'save' => 'Save ₦9,000',
                            'pct' => '30%',
                            'items' => array(
                                array('icon' => '📶', 'title' => '40GB Data + ₦5,000 Instant Airtime', 'sub' => 'All Nigerian telcos with Oct 1 speed bonus', 'price' => '₦8,400', 'was' => '₦12,000', 'off' => '-30%'),
                                array('icon' => '📺', 'title' => 'DStv / GOtv Compact + Power Bundle', 'sub' => '1-Month family entertainment + electricity token', 'price' => '₦7,000', 'was' => '₦10,000', 'off' => '-30%'),
                                array('icon' => '🎁', 'title' => '$10 Global Gift Voucher + ₦1,000 Cashback', 'sub' => 'Apple / Amazon card + instant Naira reward', 'price' => '₦5,600', 'was' => '₦8,000', 'off' => '-30%'),
                            ),
                            'peeks' => array(
                                array('tag' => '⚡ Telecom', 'off' => '-30%', 'title' => '40GB + ₦5k Air', 'sub' => 'Oct 1 Mega Pack', 'tone' => 'primary'),
                                array('tag' => 'Home Pack', 'off' => '-30%', 'title' => 'Cable + PHCN', 'sub' => 'Zero Fee Bundle', 'tone' => 'dark'),
                                array('tag' => 'Gift Card', 'off' => '-30%', 'title' => '$10 + ₦1k Back', 'sub' => 'Global Voucher', 'tone' => 'accent'),
                            ),
                        ),
                        'diaspora' => array(
                            'label' => 'Diaspora Connect',
                            'badge' => '-25%',
                            'badgeTone' => 'emerald',
                            'name' => 'Diaspora Home-Love Independence Pack',
                            'price' => '₦26,250',
                            'was' => '₦35,000',
                            'save' => 'Save ₦8,750',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🌍', 'title' => '50% Off Diaspora Remittance Fee', 'sub' => 'Send instant Naira home at zero spread markup', 'price' => '₦11,250', 'was' => '₦15,000', 'off' => '-25%'),
                                array('icon' => '📶', 'title' => 'Family 50GB Data & Voice Bundle', 'sub' => 'Split across up to 4 family Nigerian numbers', 'price' => '₦9,000', 'was' => '₦12,000', 'off' => '-25%'),
                                array('icon' => '🎉', 'title' => 'Independence Feast Voucher', 'sub' => 'Instant Chowdeck / dining e-gift for family', 'price' => '₦6,000', 'was' => '₦8,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Diaspora', 'off' => '-50%', 'title' => 'Zero-Spread FX', 'sub' => 'Home Transfer', 'tone' => 'primary'),
                                array('tag' => 'Family', 'off' => '-25%', 'title' => '50GB Multi-SIM', 'sub' => '4 Numbers', 'tone' => 'dark'),
                                array('tag' => 'Feast', 'off' => '-25%', 'title' => 'Dining E-Gift', 'sub' => 'Oct 1 Treat', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'OCT 1 UNITY VAULT • NIGERIA INDEPENDENCE',
                    'season_tag' => '🇳🇬 Green, White & Bold Progress',
                    'title_pre' => 'Build your Oct 1 pool, unlock ',
                    'title_hi' => 'Naija Independence Perks.',
                    'pack_badge' => '🎁 Independence Gift Pack • Included with Vault',
                    'pack_discount' => '📶 Data & Transfers 50% OFF',
                    'pack_title' => 'Green-White-Gold Freedom Rewards',
                    'pack_desc' => 'Pool funds for family bills, Oct 1 gifting & diaspora transfers to unlock <em>50% off transfer fees</em> + 30% data bonuses.',
                    'pack_chips' => array('🇳🇬 Zero Local Fee', '📶 Data +30% Bonus', '🎁 Oct 1 Gift Card'),
                    'vault_label' => 'Live Independence Pool',
                    'vault_title' => 'Naija Unity & Family Vault',
                    'goal' => 150000,
                    'match_pct' => 0.08,
                    'partner_label' => 'Family / Diaspora Share',
                    'partner_icon' => 'NG',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Unity Split', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Family Lead', 'r' => 0.7),
                        array('key' => 'gift', 'label' => 'Oct 1 Gift Pool', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Independence Match', '+8% Bonus', true),
                        array('Naija Data Pack', 'Up to 30% OFF', false),
                        array('Local Transfers', '₦0 Fee', false),
                    ),
                    'card1_title' => 'NAIJA GREEN CARD',
                    'card2_title' => 'OCT 1 FREEDOM PASS',
                    'modal_title' => 'Create Nigeria Independence Vault',
                    'modal_default_name' => 'Oct 1 Family & Freedom Vault',
                ),
            ),

            'ramadan' => array(
                'd1' => array(
                    'badge' => 'Ramadan Kareem & Mubarak',
                    'charm' => 'crescent',
                    'garland_colors' => array('#059669', '#fbbf24', '#1e3a8a', '#34d399'),
                    'glow_labels' => array('Moonlit Emerald', 'Crescent Glow', 'Tahajjud Calm'),
                    'burst_label' => 'Starlight Burst',
                    'tip' => 'Click anywhere for golden crescent stardust',
                ),
                'd2' => array(
                    'badge' => '🌙 Ramadan Kareem • Blessed Month',
                    'pill_off' => 'RAMADAN GIFT & CHARITY PACKS',
                    'title_pre' => 'Share light and blessings with ',
                    'title_hi' => 'Ramadan Blessing Packs.',
                    'sub' => 'Illuminated brass fanous & crescent gift packs: send Suhoor/Iftar data bundles, family utilities & Sadaqah transfers with zero fee.',
                    'right_eyebrow' => '3D Moonlit Arch & Brass Fanous',
                    'right_title' => 'Crescent & Fanous Blessing Box',
                    'right_pill' => 'Zero-Fee Sadaqah',
                    'sb_top' => 'BLESSED',
                    'sb_mid' => '25%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'RAMADAN MUBARAK PACK 🌙',
                    'guarantees' => array(
                        array('Zero-Fee Zakat', '100% Charity Pass-Through'),
                        array('Iftar Instant', 'Seconds-Fast Delivery'),
                        array('Dua E-Card', 'Custom Greeting Note'),
                    ),
                    'promos' => array(
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 25% OFF', 'title' => 'Suhoor & Iftar Data Packs', 'sub' => 'Night & Family Bundles'),
                        array('href' => '/web/Dashboard.php', 'tag' => '0% FEE', 'title' => 'Instant Sadaqah Transfers', 'sub' => 'Zero Platform Fee'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO CONVENIENCE', 'title' => 'Mosque & Home Power', 'sub' => 'Prepaid Electricity Tokens'),
                        array('href' => '/services/gift-cards.php', 'tag' => '15% OFF FX', 'title' => 'Ramadan Gift Vouchers', 'sub' => 'Global Digital Gifts'),
                    ),
                    'default_tier' => 'family',
                    'tiers' => array(
                        'suhoor' => array(
                            'label' => 'Suhoor Pack',
                            'badge' => '-20%',
                            'badgeTone' => 'emerald',
                            'name' => 'Suhoor Night Connect Bundle',
                            'price' => '₦8,000',
                            'was' => '₦10,000',
                            'save' => 'Save ₦2,000',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🌙', 'title' => '20GB Night & Morning Data', 'sub' => 'Ideal for Quran recitations, reminders & morning Suhoor', 'price' => '₦4,000', 'was' => '₦5,000', 'off' => '-20%'),
                                array('icon' => '📞', 'title' => '₦2,500 Family Call Airtime', 'sub' => 'Stay connected with parents & loved ones', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                                array('icon' => '🤲', 'title' => '₦2,000 Micro-Sadaqah Credit', 'sub' => 'Fee-free community feeding contribution', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Suhoor', 'off' => '-20%', 'title' => '20GB Data', 'sub' => 'Dawn & Night', 'tone' => 'primary'),
                                array('tag' => 'Family', 'off' => '-20%', 'title' => 'Call Credit', 'sub' => 'All Networks', 'tone' => 'dark'),
                                array('tag' => 'Charity', 'off' => '0 Fee', 'title' => 'Sadaqah Gift', 'sub' => 'Instant Credit', 'tone' => 'accent'),
                            ),
                        ),
                        'family' => array(
                            'label' => 'Iftar Family',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Grand Iftar Family Blessing Hamper',
                            'price' => '₦18,750',
                            'was' => '₦25,000',
                            'save' => 'Save ₦6,250',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '✨', 'title' => '35GB Shared Family Data + Airtime', 'sub' => 'Instant delivery to up to 3 household lines', 'price' => '₦7,500', 'was' => '₦10,000', 'off' => '-25%'),
                                array('icon' => '💡', 'title' => 'Zero-Fee Home Electricity Token', 'sub' => 'Keep the home bright through Taraweeh & Suhoor', 'price' => '₦6,000', 'was' => '₦8,000', 'off' => '-25%'),
                                array('icon' => '🕌', 'title' => 'Iftar Meal & Sadaqah E-Voucher', 'sub' => 'Instant food & charity gift note for loved ones', 'price' => '₦5,250', 'was' => '₦7,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Family', 'off' => '-25%', 'title' => '35GB Shared', 'sub' => '3 Numbers', 'tone' => 'primary'),
                                array('tag' => 'Power', 'off' => '0 Fee', 'title' => 'Home Light', 'sub' => 'Instant Token', 'tone' => 'dark'),
                                array('tag' => 'Iftar', 'off' => '-25%', 'title' => 'Meal & Dua', 'sub' => 'Blessing Card', 'tone' => 'accent'),
                            ),
                        ),
                        'zakat' => array(
                            'label' => 'Zakat & Giving',
                            'badge' => '0% FEE',
                            'badgeTone' => 'emerald',
                            'name' => 'Ramadan Zakat & Community Care Pack',
                            'price' => '₦25,000',
                            'was' => '₦30,000',
                            'save' => 'Save ₦5,000',
                            'pct' => '17%',
                            'items' => array(
                                array('icon' => '🤲', 'title' => 'Fee-Free Zakat al-Fitr Wallet Transfer', 'sub' => '100% of every Naira reaches your recipient', 'price' => '₦15,000', 'was' => '₦17,500', 'off' => '0 Fee'),
                                array('icon' => '📶', 'title' => 'Community Elder Connect Pack', 'sub' => 'Data + Airtime topped up for relatives', 'price' => '₦6,000', 'was' => '₦7,500', 'off' => '-20%'),
                                array('icon' => '🎁', 'title' => 'Ramadan Kareem Digital Keepsake', 'sub' => 'Personalized Arabic-English greeting card', 'price' => '₦4,000', 'was' => '₦5,000', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Zakat', 'off' => '0% Fee', 'title' => 'Full Delivery', 'sub' => 'No Markup', 'tone' => 'primary'),
                                array('tag' => 'Care', 'off' => '-20%', 'title' => 'Elder Top-Up', 'sub' => 'Data & Voice', 'tone' => 'dark'),
                                array('tag' => 'Dua', 'off' => 'Gift', 'title' => 'Kareem Card', 'sub' => 'Instant Send', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'RAMADAN SADAQAH & IFTAR VAULT',
                    'season_tag' => '🌙 Grace, Reflection & Generosity',
                    'title_pre' => 'Pool Iftar & Zakat funds, multiply ',
                    'title_hi' => 'shared Ramadan rewards.',
                    'pack_badge' => '🌙 Ramadan Blessing Pack • Included',
                    'pack_discount' => '🤲 0% Charity Transfer Fee',
                    'pack_title' => 'Shared Iftar & Sadaqah Multiplier',
                    'pack_desc' => 'Every Ramadan community pot removes transfer fees and unlocks <em>25% off family airtime, data & power</em>.',
                    'pack_chips' => array('🤲 0% Zakat Fee', '🌙 Night Data -25%', '💡 Zero Power Fee'),
                    'vault_label' => 'Live Blessing Pot',
                    'vault_title' => 'Community Iftar & Zakat Vault',
                    'goal' => 100000,
                    'match_pct' => 0.05,
                    'partner_label' => 'Community / Family Pool',
                    'partner_icon' => '🌙',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Family Iftar', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Zakat Lead', 'r' => 0.7),
                        array('key' => 'charity', 'label' => '100% Sadaqah Gift', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Blessing Match', '+5% Bonus', true),
                        array('Transfer Fees', '₦0 All Month', false),
                        array('Family Pack', '25% OFF', false),
                    ),
                    'card1_title' => 'RAMADAN CARE VAULT',
                    'card2_title' => 'IFTAR BLESSING PASS',
                    'modal_title' => 'Create Ramadan Blessing Vault',
                    'modal_default_name' => 'Ramadan Family Iftar & Zakat Pot',
                ),
            ),

            'eid_fitr' => array(
                'd1' => array(
                    'badge' => 'Eid Mubarak · Happy Eid al-Fitr',
                    'charm' => 'octagram',
                    'garland_colors' => array('#0d9488', '#f59e0b', '#a855f7', '#fde68a'),
                    'glow_labels' => array('Royal Hilal', 'Teal-Gold Joy', 'Starlight Calm'),
                    'burst_label' => 'Eid Confetti',
                    'tip' => 'Click anywhere for golden Eid celebration bursts',
                ),
                'd2' => array(
                    'badge' => '✨ Eid al-Fitr • Eidiya Celebration',
                    'pill_off' => 'UP TO 30% OFF EIDIYA PACKS',
                    'title_pre' => 'Send joyful Eidiya gifts with ',
                    'title_hi' => 'Eid al-Fitr Gift Hampers.',
                    'sub' => 'Celebrate the end of fasting with jewel-toned 3D Eidiya gift boxes: instant cash gifts, data packs & global gift cards.',
                    'right_eyebrow' => '3D Eidiya Gift Stack & Hilal Crown',
                    'right_title' => 'Royal Teal & Gold Eidiya Box',
                    'right_pill' => 'Instant Eidiya',
                    'sb_top' => 'EID',
                    'sb_mid' => '30%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'EID MUBARAK EIDIYA BOX ✨',
                    'guarantees' => array(
                        array('Instant Eidiya', 'Delivered in Seconds'),
                        array('Multi-Gift Pack', 'Data + Cash + Cards'),
                        array('Eid Mubarak Card', 'Bespoke Gold Note'),
                    ),
                    'promos' => array(
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 30% OFF', 'title' => 'Eidiya Data & Airtime', 'sub' => 'Instant Family Top-Up'),
                        array('href' => '/services/gift-cards.php', 'tag' => '20% OFF FX', 'title' => 'Eidiya Gift Cards', 'sub' => 'Apple, PlayStation, Netflix'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO FEE', 'title' => 'Festive Cable & Power', 'sub' => 'Home Entertainment'),
                        array('href' => '/web/Dashboard.php', 'tag' => 'INSTANT', 'title' => 'Cash Eidiya Transfers', 'sub' => 'Send Worldwide'),
                    ),
                    'default_tier' => 'feast',
                    'tiers' => array(
                        'youth' => array(
                            'label' => 'Youth Eidiya',
                            'badge' => '-20%',
                            'badgeTone' => 'emerald',
                            'name' => 'Youth Eidiya Digital Gift Pack',
                            'price' => '₦10,000',
                            'was' => '₦12,500',
                            'save' => 'Save ₦2,500',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🎮', 'title' => 'Gaming & Streaming E-Voucher', 'sub' => 'PlayStation, Steam, or Spotify gift code', 'price' => '₦4,800', 'was' => '₦6,000', 'off' => '-20%'),
                                array('icon' => '📶', 'title' => '15GB Eid Weekend Data + Airtime', 'sub' => 'Share photos, calls & Eid greetings all week', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                                array('icon' => '💛', 'title' => '₦2,000 Cash Eidiya + Greeting', 'sub' => 'Direct wallet credit with Eid Mubarak card', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Eidiya', 'off' => '-20%', 'title' => 'Gaming Code', 'sub' => 'Instant Voucher', 'tone' => 'primary'),
                                array('tag' => 'Data', 'off' => '-20%', 'title' => '15GB Weekend', 'sub' => 'All Networks', 'tone' => 'dark'),
                                array('tag' => 'Cash', 'off' => 'Gift', 'title' => '₦2,000 Credit', 'sub' => 'Eid Note', 'tone' => 'accent'),
                            ),
                        ),
                        'feast' => array(
                            'label' => 'Family Feast',
                            'badge' => '-30%',
                            'badgeTone' => 'gold',
                            'name' => 'Royal Family Eidiya Celebration Pack',
                            'price' => '₦21,000',
                            'was' => '₦30,000',
                            'save' => 'Save ₦9,000',
                            'pct' => '30%',
                            'items' => array(
                                array('icon' => '🎁', 'title' => '$15 Global Gift Card + Cash Eidiya', 'sub' => 'Apple / Amazon card plus instant wallet credit', 'price' => '₦9,100', 'was' => '₦13,000', 'off' => '-30%'),
                                array('icon' => '📶', 'title' => '35GB Family Data & Call Pass', 'sub' => 'Keep the whole gathering online and connected', 'price' => '₦6,300', 'was' => '₦9,000', 'off' => '-30%'),
                                array('icon' => '📺', 'title' => 'Cable TV & Zero-Fee Home Power', 'sub' => 'Festive movie channels + electricity token', 'price' => '₦5,600', 'was' => '₦8,000', 'off' => '-30%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Global', 'off' => '-30%', 'title' => '$15 Eidiya', 'sub' => 'Apple / Amazon', 'tone' => 'primary'),
                                array('tag' => 'Family', 'off' => '-30%', 'title' => '35GB + Calls', 'sub' => 'Instant Credit', 'tone' => 'dark'),
                                array('tag' => 'Home', 'off' => '0 Fee', 'title' => 'TV + Power', 'sub' => 'Feast Ready', 'tone' => 'accent'),
                            ),
                        ),
                        'global' => array(
                            'label' => 'Global Eid',
                            'badge' => '-25%',
                            'badgeTone' => 'emerald',
                            'name' => 'Global Eid Cross-Border Hamper',
                            'price' => '₦26,250',
                            'was' => '₦35,000',
                            'save' => 'Save ₦8,750',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🌍', 'title' => '50% Off International Eidiya Transfer', 'sub' => 'Send celebratory cash across borders instantly', 'price' => '₦11,250', 'was' => '₦15,000', 'off' => '-25%'),
                                array('icon' => '🎬', 'title' => 'Streaming Duo + Gift Voucher', 'sub' => '1-Month premium entertainment pass', 'price' => '₦8,250', 'was' => '₦11,000', 'off' => '-25%'),
                                array('icon' => '✨', 'title' => '25GB Data + Custom Eid Card', 'sub' => 'Instant delivery with royal gold greeting', 'price' => '₦6,750', 'was' => '₦9,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Cross-Border', 'off' => '-50%', 'title' => 'Global Eidiya', 'sub' => 'Half FX Fee', 'tone' => 'primary'),
                                array('tag' => 'Stream', 'off' => '-25%', 'title' => 'Duo Pass', 'sub' => '30 Days', 'tone' => 'dark'),
                                array('tag' => 'Data', 'off' => '-25%', 'title' => '25GB + Card', 'sub' => 'Eid Mubarak', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'EID AL-FITR EIDIYA SPLIT VAULT',
                    'season_tag' => '✨ Gratitude, Joy & Shared Blessings',
                    'title_pre' => 'Pool Eidiya gifts together, unlock ',
                    'title_hi' => 'instant Eid bonuses.',
                    'pack_badge' => '🎁 Eidiya Gift Pack • Included',
                    'pack_discount' => '🌍 Global Eidiya 50% OFF',
                    'pack_title' => 'Royal Hilal Eidiya Rewards',
                    'pack_desc' => 'Every Eid celebration pot unlocks <em>50% off international Eidiya transfers</em> + 30% off family data & gift cards.',
                    'pack_chips' => array('✨ Global Eidiya -50%', '📶 Family Data -30%', '🎁 Gift Cards'),
                    'vault_label' => 'Live Eidiya Pot',
                    'vault_title' => 'Family Eid Feast & Eidiya Vault',
                    'goal' => 120000,
                    'match_pct' => 0.06,
                    'partner_label' => 'Family / Sibling Share',
                    'partner_icon' => '✨',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Sibling Split', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Elder Lead', 'r' => 0.7),
                        array('key' => 'eidiya', 'label' => '100% Eidiya Gift', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Eidiya Match', '+6% Bonus', true),
                        array('Eid Gift Pack', 'Up to 30% OFF', false),
                        array('FX Transfers', '50% OFF Fee', false),
                    ),
                    'card1_title' => 'EIDIYA HOST VAULT',
                    'card2_title' => 'EID MUBARAK PASS',
                    'modal_title' => 'Create Eid al-Fitr Eidiya Vault',
                    'modal_default_name' => 'Eid Family Feast & Eidiya Pot',
                ),
            ),

            'easter' => array(
                'd1' => array(
                    'badge' => 'Happy Easter & Spring Renewal',
                    'charm' => 'blossom',
                    'garland_colors' => array('#8b5cf6', '#10b981', '#fbbf24', '#f472b6'),
                    'glow_labels' => array('Spring Bloom', 'Sunlit Pastel', 'Twilight Calm'),
                    'burst_label' => 'Petal Gust',
                    'tip' => 'Click anywhere for spring blossom & golden sparkles',
                ),
                'd2' => array(
                    'badge' => '🌷 Easter & Spring • Renewal Packs',
                    'pill_off' => 'UP TO 25% OFF SPRING BASKETS',
                    'title_pre' => 'Unwrap bright beginnings with ',
                    'title_hi' => 'Easter Spring Gift Baskets.',
                    'sub' => 'Iridescent 3D Easter eggs & golden spring lilies cradling discounted family data, streaming passes & holiday treat vouchers.',
                    'right_eyebrow' => '3D Iridescent Eggs & Spring Basket',
                    'right_title' => 'Spring Bloom Easter Basket',
                    'right_pill' => 'Holiday Instant',
                    'sb_top' => 'SPRING',
                    'sb_mid' => '25%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'HAPPY EASTER BASKET 🌷',
                    'guarantees' => array(
                        array('Holiday Instant', 'Seconds-Fast Delivery'),
                        array('Family Ready', 'Data + Streaming + Power'),
                        array('Spring Note', 'Custom Greeting Card'),
                    ),
                    'promos' => array(
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 25% OFF', 'title' => 'Easter Weekend Data', 'sub' => 'High-Speed Bundles'),
                        array('href' => '/services/gift-cards.php', 'tag' => '20% OFF FX', 'title' => 'Spring Treat Gift Cards', 'sub' => 'Apple, Netflix, Roblox'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO FEE', 'title' => 'Family Cable & Power', 'sub' => 'DStv, GOtv, Electricity'),
                        array('href' => '/web/Dashboard.php', 'tag' => 'FREE ISSUE', 'title' => 'Spring Virtual Cards', 'sub' => 'Travel & Shopping Ready'),
                    ),
                    'default_tier' => 'weekend',
                    'tiers' => array(
                        'bloom' => array(
                            'label' => 'Spring Bloom',
                            'badge' => '-20%',
                            'badgeTone' => 'emerald',
                            'name' => 'Spring Bloom Easter Basket',
                            'price' => '₦9,600',
                            'was' => '₦12,000',
                            'save' => 'Save ₦2,400',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🌸', 'title' => '15GB Easter Weekend Data + Airtime', 'sub' => 'Instant delivery to all networks', 'price' => '₦4,400', 'was' => '₦5,500', 'off' => '-20%'),
                                array('icon' => '🎬', 'title' => 'Family Movie & Music Stream Pass', 'sub' => '1-Month Showmax + Spotify voucher', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                                array('icon' => '🧺', 'title' => 'Easter Greeting + ₦500 Cashback', 'sub' => 'Spring e-card with instant wallet bonus', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Weekend', 'off' => '-20%', 'title' => '15GB + Voice', 'sub' => 'All Networks', 'tone' => 'primary'),
                                array('tag' => 'Movies', 'off' => '-20%', 'title' => 'Stream Pass', 'sub' => '30 Days', 'tone' => 'dark'),
                                array('tag' => 'Basket', 'off' => '+₦500', 'title' => 'Spring E-Card', 'sub' => 'Bonus Credit', 'tone' => 'accent'),
                            ),
                        ),
                        'weekend' => array(
                            'label' => 'Family Weekend',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Golden Egg Family Easter Hamper',
                            'price' => '₦18,750',
                            'was' => '₦25,000',
                            'save' => 'Save ₦6,250',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🥚', 'title' => '$10 Apple / Roblox / PlayStation Card', 'sub' => 'Instant digital code for family fun', 'price' => '₦7,500', 'was' => '₦10,000', 'off' => '-25%'),
                                array('icon' => '📶', 'title' => '30GB Family Data + ₦3,000 Airtime', 'sub' => 'Keep everyone connected over the holiday', 'price' => '₦6,000', 'was' => '₦8,000', 'off' => '-25%'),
                                array('icon' => '⚡', 'title' => 'DStv Family + Zero-Fee Power Token', 'sub' => 'Holiday TV & prepaid electricity bundle', 'price' => '₦5,250', 'was' => '₦7,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Family Fun', 'off' => '-25%', 'title' => '$10 Gift Code', 'sub' => 'Apple / Roblox', 'tone' => 'primary'),
                                array('tag' => 'Connect', 'off' => '-25%', 'title' => '30GB + ₦3k', 'sub' => 'Holiday Pack', 'tone' => 'dark'),
                                array('tag' => 'Home', 'off' => '0 Fee', 'title' => 'TV + Power', 'sub' => 'Instant Token', 'tone' => 'accent'),
                            ),
                        ),
                        'treat' => array(
                            'label' => 'Holiday Treat',
                            'badge' => '-22%',
                            'badgeTone' => 'pink',
                            'name' => 'Easter Brunch & Travel Treat Pack',
                            'price' => '₦23,400',
                            'was' => '₦30,000',
                            'save' => 'Save ₦6,600',
                            'pct' => '22%',
                            'items' => array(
                                array('icon' => '🍽️', 'title' => 'Dining & Ride-Share E-Voucher', 'sub' => 'Sunday Easter brunch & family ride credit', 'price' => '₦10,900', 'was' => '₦14,000', 'off' => '-22%'),
                                array('icon' => '🌐', 'title' => 'Global Roaming Data + ₦5k Airtime', 'sub' => 'Seamless travel connectivity', 'price' => '₦7,800', 'was' => '₦10,000', 'off' => '-22%'),
                                array('icon' => '🌷', 'title' => 'Spring Blessing Card + Cashback', 'sub' => 'Instant bonus credited to wallet', 'price' => '₦4,700', 'was' => '₦6,000', 'off' => '-22%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Brunch', 'off' => '-22%', 'title' => 'Dining Voucher', 'sub' => 'Instant Send', 'tone' => 'primary'),
                                array('tag' => 'Travel', 'off' => '-22%', 'title' => 'Roam + ₦5k', 'sub' => 'Holiday Ready', 'tone' => 'dark'),
                                array('tag' => 'Bonus', 'off' => '-22%', 'title' => 'Cashback', 'sub' => 'Spring Card', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'SPRING RENEWAL & HOLIDAY VAULT',
                    'season_tag' => '🌷 Hope, Renewal & Bright Horizons',
                    'title_pre' => 'Save for Easter getaways, unlock ',
                    'title_hi' => 'spring renewal bonuses.',
                    'pack_badge' => '🥚 Golden Egg Gift Pack • Included',
                    'pack_discount' => '🌷 Holiday Travel & Data -25%',
                    'pack_title' => 'Spring Horizon Bonus Perks',
                    'pack_desc' => 'Every Easter holiday goal unlocks <em>25% off weekend data & dining vouchers</em> plus zero-fee local utility payments.',
                    'pack_chips' => array('🌷 Holiday Data -25%', '🎬 Stream Pass', '⚡ Zero Power Fee'),
                    'vault_label' => 'Live Spring Goal',
                    'vault_title' => 'Easter Getaway & Family Pot',
                    'goal' => 100000,
                    'match_pct' => 0.05,
                    'partner_label' => 'Family / Friend Share',
                    'partner_icon' => '🌷',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Family Split', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Host Lead', 'r' => 0.7),
                        array('key' => 'solo', 'label' => 'Spring Egg Goal', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Spring Match', '+5% Bonus', true),
                        array('Easter Basket', 'Up to 25% OFF', false),
                        array('Utility Bills', 'Zero Fee', false),
                    ),
                    'card1_title' => 'SPRING HOST CARD',
                    'card2_title' => 'EASTER BLOOM PASS',
                    'modal_title' => 'Create Easter Spring Vault',
                    'modal_default_name' => 'Easter Weekend & Brunch Pot',
                ),
            ),

            'africa_day' => array(
                'd1' => array(
                    'badge' => 'Happy Africa Day · May 25',
                    'charm' => 'sun',
                    'garland_colors' => array('#059669', '#f59e0b', '#dc2626', '#fde68a'),
                    'glow_labels' => array('Savanna Gold', 'Kente Pulse', 'Unity Night'),
                    'burst_label' => 'Unity Burst',
                    'tip' => 'Click anywhere for pan-African gold & emerald sparks',
                ),
                'd2' => array(
                    'badge' => '🌍 Africa Day • May 25 Continental Pride',
                    'pill_off' => 'UP TO 30% OFF PAN-AFRICAN PACKS',
                    'title_pre' => 'Powering borderless growth with ',
                    'title_hi' => 'Africa Day Heritage Packs.',
                    'sub' => '3D golden continent emblem & Kente-trimmed gift parcels: cross-border wallets, roaming data & creator digital cards.',
                    'right_eyebrow' => '3D Golden Continent & Kente Rings',
                    'right_title' => 'Pan-African Unity Gift Pack',
                    'right_pill' => 'Borderless Instant',
                    'sb_top' => 'AFRICA',
                    'sb_mid' => '30%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'PAN-AFRICAN UNITY PACK 🌍',
                    'guarantees' => array(
                        array('Borderless Speed', 'Multi-Country Delivery'),
                        array('Creator Friendly', 'USD & Local Cards'),
                        array('Ubuntu Bonus', 'Cashback on Every Pack'),
                    ),
                    'promos' => array(
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 30% OFF', 'title' => 'Continental Data & Voice', 'sub' => 'Fast Telecom Top-Ups'),
                        array('href' => '/web/Dashboard.php', 'tag' => '50% OFF FX', 'title' => 'Pan-African Transfers', 'sub' => 'Borderless Payouts'),
                        array('href' => '/services/gift-cards.php', 'tag' => '20% OFF FEE', 'title' => 'Creator & Tech Gift Cards', 'sub' => 'AWS, Apple, Spotify, Steam'),
                        array('href' => '/web/Dashboard.php', 'tag' => 'FREE ISSUE', 'title' => 'Ubuntu Virtual Cards', 'sub' => 'Global Online Spend'),
                    ),
                    'default_tier' => 'business',
                    'tiers' => array(
                        'roam' => array(
                            'label' => 'Diaspora Roam',
                            'badge' => '-20%',
                            'badgeTone' => 'emerald',
                            'name' => 'Ubuntu Connect Starter Pack',
                            'price' => '₦11,200',
                            'was' => '₦14,000',
                            'save' => 'Save ₦2,800',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🌍', 'title' => '20GB Continental Data + Call Credit', 'sub' => 'Seamless cross-border connectivity', 'price' => '₦5,600', 'was' => '₦7,000', 'off' => '-20%'),
                                array('icon' => '💳', 'title' => 'Virtual Dollar Card Activation', 'sub' => 'Instant card for global SaaS & subscriptions', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                                array('icon' => '☀️', 'title' => 'Heritage E-Card + ₦500 Bonus', 'sub' => 'Instant cashback credited to wallet', 'price' => '₦2,400', 'was' => '₦3,000', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Connect', 'off' => '-20%', 'title' => '20GB + Voice', 'sub' => 'Instant Delivery', 'tone' => 'primary'),
                                array('tag' => 'USD Card', 'off' => '-20%', 'title' => 'Global Spend', 'sub' => 'SaaS Ready', 'tone' => 'dark'),
                                array('tag' => 'Unity', 'off' => '+₦500', 'title' => 'Heritage Card', 'sub' => 'Cashback', 'tone' => 'accent'),
                            ),
                        ),
                        'business' => array(
                            'label' => 'Pan-African Pro',
                            'badge' => '-30%',
                            'badgeTone' => 'gold',
                            'name' => 'Pan-African Innovation & Creator Pack',
                            'price' => '₦24,500',
                            'was' => '₦35,000',
                            'save' => 'Save ₦10,500',
                            'pct' => '30%',
                            'items' => array(
                                array('icon' => '🚀', 'title' => '45GB Creator Data + ₦5,000 Airtime', 'sub' => 'High-speed upload & global calling pack', 'price' => '₦9,100', 'was' => '₦13,000', 'off' => '-30%'),
                                array('icon' => '🌐', 'title' => '50% Off Cross-Border Transfer Fees', 'sub' => 'Send funds across African & diaspora corridors', 'price' => '₦8,400', 'was' => '₦12,000', 'off' => '-30%'),
                                array('icon' => '🎁', 'title' => '$15 Cloud / Apple Gift Voucher', 'sub' => 'Instant global digital code + ₦1,000 bonus', 'price' => '₦7,000', 'was' => '₦10,000', 'off' => '-30%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Creator', 'off' => '-30%', 'title' => '45GB + ₦5k', 'sub' => 'Upload Speed', 'tone' => 'primary'),
                                array('tag' => 'Corridor', 'off' => '-50%', 'title' => 'FX Fee Cut', 'sub' => 'Cross-Border', 'tone' => 'dark'),
                                array('tag' => 'Voucher', 'off' => '-30%', 'title' => '$15 Tech Card', 'sub' => '+₦1k Bonus', 'tone' => 'accent'),
                            ),
                        ),
                        'creator' => array(
                            'label' => 'Culture Pack',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Afrobeats & Heritage Culture Bundle',
                            'price' => '₦15,000',
                            'was' => '₦20,000',
                            'save' => 'Save ₦5,000',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🎵', 'title' => 'Apple Music & Spotify 2-Month Pass', 'sub' => 'Stream African hits worldwide without limits', 'price' => '₦6,000', 'was' => '₦8,000', 'off' => '-25%'),
                                array('icon' => '📶', 'title' => '25GB Streaming Data Bundle', 'sub' => 'Zero throttling across major networks', 'price' => '₦5,250', 'was' => '₦7,000', 'off' => '-25%'),
                                array('icon' => '⚡', 'title' => 'Cable TV + Heritage E-Gift', 'sub' => 'Instant home entertainment credit', 'price' => '₦3,750', 'was' => '₦5,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Music', 'off' => '-25%', 'title' => '2-Mo Stream', 'sub' => 'Apple / Spotify', 'tone' => 'primary'),
                                array('tag' => 'Data', 'off' => '-25%', 'title' => '25GB Stream', 'sub' => 'High Speed', 'tone' => 'dark'),
                                array('tag' => 'Home', 'off' => '-25%', 'title' => 'Cable + Gift', 'sub' => 'Instant Credit', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'UBUNTU BORDERLESS VAULT • AFRICA DAY',
                    'season_tag' => '🌍 Unity, Innovation & Continental Pride',
                    'title_pre' => 'Fund together across borders, unlock ',
                    'title_hi' => 'Ubuntu growth perks.',
                    'pack_badge' => '🌍 Pan-African Unity Pack • Included',
                    'pack_discount' => '⚡ Borderless FX 50% OFF',
                    'pack_title' => 'Cross-Border Creator & Trade Perks',
                    'pack_desc' => 'Every Africa Day vault unlocks <em>50% off diaspora transfers</em>, virtual USD card issuance & 30% off creator data.',
                    'pack_chips' => array('🌍 Global FX -50%', '💳 Free USD Card', '📶 Data -30%'),
                    'vault_label' => 'Live Unity Vault',
                    'vault_title' => 'Pan-African Venture & Family Pot',
                    'goal' => 150000,
                    'match_pct' => 0.06,
                    'partner_label' => 'Partner / Team Share',
                    'partner_icon' => '☀️',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Co-Founder', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Diaspora Lead', 'r' => 0.7),
                        array('key' => 'team', 'label' => '100% Unity Pool', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Unity Match', '+6% Bonus', true),
                        array('Heritage Pack', 'Up to 30% OFF', false),
                        array('Cross-Border', '50% OFF Fee', false),
                    ),
                    'card1_title' => 'UBUNTU FOUNDER CARD',
                    'card2_title' => 'AFRICA DAY GLOBAL',
                    'modal_title' => 'Create Africa Day Unity Vault',
                    'modal_default_name' => 'Ubuntu Cross-Border & Creator Pot',
                ),
            ),

            'eid_adha' => array(
                'd1' => array(
                    'badge' => 'Eid al-Adha Mubarak',
                    'charm' => 'crescent',
                    'garland_colors' => array('#1d4ed8', '#d97706', '#10b981', '#fde68a'),
                    'glow_labels' => array('Sapphire Sanctuary', 'Amber Gold', 'Midnight Peace'),
                    'burst_label' => 'Blessing Spark',
                    'tip' => 'Click anywhere for sapphire & gold Eid al-Adha sparkles',
                ),
                'd2' => array(
                    'badge' => '🕌 Eid al-Adha • Feast & Sharing Packs',
                    'pill_off' => 'ZERO-FEE SHARING & ADHA HAMPERS',
                    'title_pre' => 'Celebrate devotion and giving with ',
                    'title_hi' => 'Eid al-Adha Gift Coffers.',
                    'sub' => 'Sapphire & burnished-gold sanctuary domes with instant Qurbani sharing transfers, family utility packs & global gift vouchers.',
                    'right_eyebrow' => '3D Sanctuary Arch & Gift Coffers',
                    'right_title' => 'Sapphire & Amber Adha Coffer',
                    'right_pill' => '0% Sharing Fee',
                    'sb_top' => 'ADHA',
                    'sb_mid' => '25%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'EID AL-ADHA MUBARAK 🕌',
                    'guarantees' => array(
                        array('0% Qurbani Fee', 'Full Gift Value Delivered'),
                        array('Family Utilities', 'Power + Cable + Data'),
                        array('Sanctuary Card', 'Personalized Blessing'),
                    ),
                    'promos' => array(
                        array('href' => '/web/Dashboard.php', 'tag' => '0% FEE', 'title' => 'Qurbani Sharing Transfers', 'sub' => 'Send Family Contributions'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 25% OFF', 'title' => 'Adha Family Data & Voice', 'sub' => 'All Networks Instant'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO FEE', 'title' => 'Home Power & Cable', 'sub' => 'Prepaid Electricity & TV'),
                        array('href' => '/services/gift-cards.php', 'tag' => '20% OFF FX', 'title' => 'Global Eid Vouchers', 'sub' => 'Digital Gift Cards'),
                    ),
                    'default_tier' => 'table',
                    'tiers' => array(
                        'share' => array(
                            'label' => 'Community Share',
                            'badge' => '0% FEE',
                            'badgeTone' => 'emerald',
                            'name' => 'Adha Community Sharing Pack',
                            'price' => '₦12,000',
                            'was' => '₦15,000',
                            'save' => 'Save ₦3,000',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🤲', 'title' => 'Fee-Free Community Sharing Credit', 'sub' => 'Zero platform fee on family & charity transfers', 'price' => '₦6,000', 'was' => '₦7,500', 'off' => '0 Fee'),
                                array('icon' => '📶', 'title' => '15GB Family Data + Voice Credit', 'sub' => 'Stay in touch with loved ones everywhere', 'price' => '₦4,000', 'was' => '₦5,000', 'off' => '-20%'),
                                array('icon' => '🕌', 'title' => 'Eid al-Adha Blessing E-Card', 'sub' => 'Custom sapphire-gold digital greeting', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Sharing', 'off' => '0 Fee', 'title' => 'Community Gift', 'sub' => 'Full Value', 'tone' => 'primary'),
                                array('tag' => 'Connect', 'off' => '-20%', 'title' => '15GB + Voice', 'sub' => 'All Networks', 'tone' => 'dark'),
                                array('tag' => 'Blessing', 'off' => '-20%', 'title' => 'Adha E-Card', 'sub' => 'Instant Note', 'tone' => 'accent'),
                            ),
                        ),
                        'table' => array(
                            'label' => 'Family Table',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Grand Family Table Adha Coffer',
                            'price' => '₦22,500',
                            'was' => '₦30,000',
                            'save' => 'Save ₦7,500',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🍽️', 'title' => 'Feast & Grocery E-Gift Voucher', 'sub' => 'Instant digital dining & household credit', 'price' => '₦9,750', 'was' => '₦13,000', 'off' => '-25%'),
                                array('icon' => '⚡', 'title' => 'Home Electricity + Cable Bouquet', 'sub' => 'Zero convenience fee on power & TV', 'price' => '₦6,750', 'was' => '₦9,000', 'off' => '-25%'),
                                array('icon' => '📶', 'title' => '30GB Family Data + ₦3k Airtime', 'sub' => 'Multi-line instant festive top-up', 'price' => '₦6,000', 'was' => '₦8,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Feast', 'off' => '-25%', 'title' => 'Dining Gift', 'sub' => 'Household Ready', 'tone' => 'primary'),
                                array('tag' => 'Home', 'off' => '0 Fee', 'title' => 'Power + TV', 'sub' => 'Instant Token', 'tone' => 'dark'),
                                array('tag' => 'Data', 'off' => '-25%', 'title' => '30GB + ₦3k', 'sub' => 'Family Pack', 'tone' => 'accent'),
                            ),
                        ),
                        'global' => array(
                            'label' => 'Global Blessing',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Global Diaspora Adha Blessing Pack',
                            'price' => '₦30,000',
                            'was' => '₦40,000',
                            'save' => 'Save ₦10,000',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🌍', 'title' => '50% Off International Adha Transfer', 'sub' => 'Send Qurbani & family support abroad for less', 'price' => '₦15,000', 'was' => '₦20,000', 'off' => '-25%'),
                                array('icon' => '🎁', 'title' => '$15 Global Retail Voucher', 'sub' => 'Apple / Amazon instant digital code', 'price' => '₦9,000', 'was' => '₦12,000', 'off' => '-25%'),
                                array('icon' => '📶', 'title' => '25GB Home Data + Blessing Card', 'sub' => 'Top up parents or relatives back home', 'price' => '₦6,000', 'was' => '₦8,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Diaspora', 'off' => '-50%', 'title' => 'Global FX Cut', 'sub' => 'Instant Payout', 'tone' => 'primary'),
                                array('tag' => 'Voucher', 'off' => '-25%', 'title' => '$15 Global', 'sub' => 'Apple / Amazon', 'tone' => 'dark'),
                                array('tag' => 'Home', 'off' => '-25%', 'title' => '25GB + Note', 'sub' => 'Family Line', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'ADHA QURBANI & COMMUNITY POOL',
                    'season_tag' => '🕌 Devotion, Sacrifice & Community',
                    'title_pre' => 'Pool family Qurbani funds, unlock ',
                    'title_hi' => 'fee-free Adha sharing.',
                    'pack_badge' => '🕌 Adha Sharing Pack • Included',
                    'pack_discount' => '🤲 0% Qurbani Pool Fee',
                    'pack_title' => 'Community Sharing & Feast Perks',
                    'pack_desc' => 'Every pooled Adha vault removes local transfer fees and grants <em>50% off international transfers</em> + 25% off home bills.',
                    'pack_chips' => array('🤲 0% Local Fee', '🌍 Global FX -50%', '⚡ Home Bills -25%'),
                    'vault_label' => 'Live Adha Pool',
                    'vault_title' => 'Family Qurbani & Feast Vault',
                    'goal' => 160000,
                    'match_pct' => 0.05,
                    'partner_label' => 'Family / Community Share',
                    'partner_icon' => '🕌',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Equal Pool', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Host Share', 'r' => 0.7),
                        array('key' => 'full', 'label' => '100% Charity Pool', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Adha Match', '+5% Bonus', true),
                        array('Local Sharing', '₦0 Fee', false),
                        array('Family Hamper', '25% OFF', false),
                    ),
                    'card1_title' => 'ADHA HOST VAULT',
                    'card2_title' => 'QURBANI SHARE PASS',
                    'modal_title' => 'Create Eid al-Adha Community Vault',
                    'modal_default_name' => 'Adha Family & Community Pool',
                ),
            ),

            'independence_midyear' => array(
                'd1' => array(
                    'badge' => 'Happy Mid-Year Independence',
                    'charm' => 'star',
                    'garland_colors' => array('#2563eb', '#ef4444', '#f8fafc', '#fbbf24'),
                    'glow_labels' => array('Liberty Spark', 'Cobalt-Crimson', 'Night Sky'),
                    'burst_label' => 'Firework Burst',
                    'tip' => 'Click anywhere for starlight firework bursts',
                ),
                'd2' => array(
                    'badge' => '🎆 Mid-Year Independence • Freedom Packs',
                    'pill_off' => 'UP TO 30% OFF SUMMER FREEDOM',
                    'title_pre' => 'Light up the sky with ',
                    'title_hi' => 'Liberty & Travel Gift Packs.',
                    'sub' => '3D star-spangled metallic shield & firework bursts: unlock travel roaming data, global virtual cards & summer gift vouchers.',
                    'right_eyebrow' => '3D Liberty Shield & Starbursts',
                    'right_title' => 'Starlight Liberty Gift Pack',
                    'right_pill' => 'Summer Instant',
                    'sb_top' => 'LIBERTY',
                    'sb_mid' => '30%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'MID-YEAR FREEDOM PACK 🎆',
                    'guarantees' => array(
                        array('Travel Ready', 'Global Roaming & FX'),
                        array('Instant Codes', 'Digital Gift Cards'),
                        array('Zero Hidden Fee', 'Transparent Pricing'),
                    ),
                    'promos' => array(
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 30% OFF', 'title' => 'Summer Travel Data', 'sub' => 'Roaming & Local Packs'),
                        array('href' => '/services/gift-cards.php', 'tag' => '25% OFF FX', 'title' => 'Travel & Dining Cards', 'sub' => 'Uber, Airbnb, Apple, Amazon'),
                        array('href' => '/web/Dashboard.php', 'tag' => 'FREE ISSUE', 'title' => 'Liberty USD Virtual Card', 'sub' => 'Accepted Globally'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO FEE', 'title' => 'Weekend Streaming & Power', 'sub' => 'Instant Delivery'),
                    ),
                    'default_tier' => 'traveler',
                    'tiers' => array(
                        'spark' => array(
                            'label' => 'Weekend Spark',
                            'badge' => '-20%',
                            'badgeTone' => 'emerald',
                            'name' => 'Fireworks Weekend Starter Pack',
                            'price' => '₦10,400',
                            'was' => '₦13,000',
                            'save' => 'Save ₦2,600',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🎆', 'title' => '20GB High-Speed Weekend Data', 'sub' => 'Share fireworks, calls & livestreams instantly', 'price' => '₦4,800', 'was' => '₦6,000', 'off' => '-20%'),
                                array('icon' => '🎬', 'title' => 'Netflix / Spotify Summer Pass', 'sub' => '1-Month digital entertainment code', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                                array('icon' => '⭐', 'title' => '₦2,400 Airtime + Bonus Cashback', 'sub' => 'Instant top-up across all networks', 'price' => '₦2,400', 'was' => '₦3,000', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Data', 'off' => '-20%', 'title' => '20GB Weekend', 'sub' => 'Full Speed', 'tone' => 'primary'),
                                array('tag' => 'Stream', 'off' => '-20%', 'title' => 'Summer Pass', 'sub' => '30 Days', 'tone' => 'dark'),
                                array('tag' => 'Voice', 'off' => '-20%', 'title' => '₦2.4k + Bonus', 'sub' => 'All Networks', 'tone' => 'accent'),
                            ),
                        ),
                        'traveler' => array(
                            'label' => 'Traveler Pack',
                            'badge' => '-30%',
                            'badgeTone' => 'gold',
                            'name' => 'Liberty Traveler & Gift Card Pack',
                            'price' => '₦24,500',
                            'was' => '₦35,000',
                            'save' => 'Save ₦10,500',
                            'pct' => '30%',
                            'items' => array(
                                array('icon' => '✈️', 'title' => '$15 Travel / Dining Gift Voucher', 'sub' => 'Airbnb, Uber, or Apple digital card', 'price' => '₦9,800', 'was' => '₦14,000', 'off' => '-30%'),
                                array('icon' => '🌐', 'title' => '35GB Roam & Local Data + Airtime', 'sub' => 'Stay connected on summer trips', 'price' => '₦8,400', 'was' => '₦12,000', 'off' => '-30%'),
                                array('icon' => '💳', 'title' => 'USD Virtual Card + ₦1,500 Cashback', 'sub' => 'Spend globally with zero FX surprise', 'price' => '₦6,300', 'was' => '₦9,000', 'off' => '-30%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Travel', 'off' => '-30%', 'title' => '$15 Voucher', 'sub' => 'Uber / Airbnb', 'tone' => 'primary'),
                                array('tag' => 'Roam', 'off' => '-30%', 'title' => '35GB + Voice', 'sub' => 'Summer Pack', 'tone' => 'dark'),
                                array('tag' => 'USD Card', 'off' => '-30%', 'title' => 'Card + ₦1.5k', 'sub' => 'Global Spend', 'tone' => 'accent'),
                            ),
                        ),
                        'roam' => array(
                            'label' => 'Global Roam',
                            'badge' => '-25%',
                            'badgeTone' => 'emerald',
                            'name' => 'Global Independence Freedom Bundle',
                            'price' => '₦22,500',
                            'was' => '₦30,000',
                            'save' => 'Save ₦7,500',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🌍', 'title' => '50% Off International Transfer Fee', 'sub' => 'Fast cross-border payout at half the fee', 'price' => '₦10,500', 'was' => '₦14,000', 'off' => '-25%'),
                                array('icon' => '🎁', 'title' => 'Amazon / Steam Digital Gift Card', 'sub' => 'Instant global voucher delivery', 'price' => '₦7,500', 'was' => '₦10,000', 'off' => '-25%'),
                                array('icon' => '⚡', 'title' => 'Home Utilities & 15GB Data', 'sub' => 'Zero-fee electricity + instant data', 'price' => '₦4,500', 'was' => '₦6,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Global', 'off' => '-50%', 'title' => 'Half FX Fee', 'sub' => 'Instant Send', 'tone' => 'primary'),
                                array('tag' => 'Gift', 'off' => '-25%', 'title' => 'Amazon / Steam', 'sub' => 'Digital Code', 'tone' => 'dark'),
                                array('tag' => 'Bills', 'off' => '0 Fee', 'title' => 'Power + 15GB', 'sub' => 'Home Pack', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'LIBERTY SUMMER TRIP & FIREWORKS VAULT',
                    'season_tag' => '🎆 Liberty, Unity & Summer Fireworks',
                    'title_pre' => 'Pool summer getaway funds, unlock ',
                    'title_hi' => 'liberty travel bonuses.',
                    'pack_badge' => '🎆 Liberty Travel Pack • Included',
                    'pack_discount' => '✈️ Travel & FX 50% OFF',
                    'pack_title' => 'Starlight Summer Perks',
                    'pack_desc' => 'Every mid-year travel pot unlocks <em>50% off international transfers</em>, virtual USD cards & 30% off travel data.',
                    'pack_chips' => array('✈️ Global FX -50%', '💳 Free USD Card', '📶 Data -30%'),
                    'vault_label' => 'Live Summer Vault',
                    'vault_title' => 'Mid-Year Trip & Fireworks Pot',
                    'goal' => 120000,
                    'match_pct' => 0.05,
                    'partner_label' => 'Travel Partner Share',
                    'partner_icon' => '★',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Trip Split', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Host Lead', 'r' => 0.7),
                        array('key' => 'solo', 'label' => '100% Travel Goal', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Freedom Match', '+5% Bonus', true),
                        array('Travel Pack', 'Up to 30% OFF', false),
                        array('FX Spread', '50% OFF', false),
                    ),
                    'card1_title' => 'LIBERTY TRAVEL CARD',
                    'card2_title' => 'STARLIGHT GLOBAL PASS',
                    'modal_title' => 'Create Mid-Year Liberty Vault',
                    'modal_default_name' => 'Summer Fireworks & Travel Pot',
                ),
            ),

            'diwali' => array(
                'd1' => array(
                    'badge' => 'Happy Diwali · Shubh Deepavali',
                    'charm' => 'diya',
                    'garland_colors' => array('#f59e0b', '#db2777', '#7c3aed', '#fde68a'),
                    'glow_labels' => array('Diya Flame', 'Rangoli Radiant', 'Lotus Calm'),
                    'burst_label' => 'Diya Sparklers',
                    'tip' => 'Click anywhere for golden Diwali sparkler bursts',
                ),
                'd2' => array(
                    'badge' => '🪔 Diwali • Festival of Lights',
                    'pill_off' => 'UP TO 30% OFF SHAGUN & DIWALI BOXES',
                    'title_pre' => 'Illuminate every home with ',
                    'title_hi' => 'Diwali Prosperity Hampers.',
                    'sub' => '3D glowing brass diya lamps & layered lotus rangoli mandalas paired with Shagun gift cards, festive data & zero-fee power.',
                    'right_eyebrow' => '3D Brass Diyas & Lotus Rangoli',
                    'right_title' => 'Saffron & Magenta Shagun Box',
                    'right_pill' => 'Shubh Instant',
                    'sb_top' => 'DIWALI',
                    'sb_mid' => '30%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'SHUBH DEEPAVALI HAMPER 🪔',
                    'guarantees' => array(
                        array('Shagun Instant', 'Delivered in Seconds'),
                        array('Lotus Gift Pack', 'Vouchers + Power + Data'),
                        array('Blessing Note', 'Gold Foil E-Card'),
                    ),
                    'promos' => array(
                        array('href' => '/services/gift-cards.php', 'tag' => '25% OFF FX', 'title' => 'Shagun Digital Gift Cards', 'sub' => 'Amazon, Apple, Tanishq-Ready'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 30% OFF', 'title' => 'Deepavali Data & Calls', 'sub' => 'Video Greetings All Night'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO FEE', 'title' => 'Home Lights & Power', 'sub' => 'Zero-Fee Electricity Tokens'),
                        array('href' => '/web/Dashboard.php', 'tag' => '50% OFF FX', 'title' => 'Global Shagun Transfers', 'sub' => 'Instant Family Credit'),
                    ),
                    'default_tier' => 'mithai',
                    'tiers' => array(
                        'diya' => array(
                            'label' => 'Diya Spark',
                            'badge' => '-20%',
                            'badgeTone' => 'gold',
                            'name' => 'Golden Diya Starter Shagun Pack',
                            'price' => '₦10,000',
                            'was' => '₦12,500',
                            'save' => 'Save ₦2,500',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🪔', 'title' => '15GB Festival Data + Call Pack', 'sub' => 'Video-call family & share Diwali wishes', 'price' => '₦4,400', 'was' => '₦5,500', 'off' => '-20%'),
                                array('icon' => '💡', 'title' => 'Zero-Fee Home Power Token', 'sub' => 'Keep every rangoli & diya glowing', 'price' => '₦3,600', 'was' => '₦4,500', 'off' => '-20%'),
                                array('icon' => '🪷', 'title' => 'Lotus E-Card + ₦500 Shagun Bonus', 'sub' => 'Instant festive credit to wallet', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Diwali', 'off' => '-20%', 'title' => '15GB + Voice', 'sub' => 'Video Wishes', 'tone' => 'primary'),
                                array('tag' => 'Lights', 'off' => '0 Fee', 'title' => 'Home Power', 'sub' => 'Instant Token', 'tone' => 'dark'),
                                array('tag' => 'Shagun', 'off' => '+₦500', 'title' => 'Lotus E-Card', 'sub' => 'Bonus Credit', 'tone' => 'accent'),
                            ),
                        ),
                        'mithai' => array(
                            'label' => 'Royal Mithai Box',
                            'badge' => '-30%',
                            'badgeTone' => 'gold',
                            'name' => 'Royal Rangoli & Shagun Gift Hamper',
                            'price' => '₦21,000',
                            'was' => '₦30,000',
                            'save' => 'Save ₦9,000',
                            'pct' => '30%',
                            'items' => array(
                                array('icon' => '🎁', 'title' => '$15 Amazon / Apple Shagun Voucher', 'sub' => 'Instant digital gift card for loved ones', 'price' => '₦9,100', 'was' => '₦13,000', 'off' => '-30%'),
                                array('icon' => '📶', 'title' => '35GB Family Data + ₦4k Airtime', 'sub' => 'Multi-network instant delivery', 'price' => '₦6,300', 'was' => '₦9,000', 'off' => '-30%'),
                                array('icon' => '✨', 'title' => 'Sweet Box Voucher + Home Power', 'sub' => 'Festive treats & electricity token', 'price' => '₦5,600', 'was' => '₦8,000', 'off' => '-30%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Shagun', 'off' => '-30%', 'title' => '$15 Voucher', 'sub' => 'Amazon / Apple', 'tone' => 'primary'),
                                array('tag' => 'Family', 'off' => '-30%', 'title' => '35GB + ₦4k', 'sub' => 'All Networks', 'tone' => 'dark'),
                                array('tag' => 'Treats', 'off' => '-30%', 'title' => 'Sweets + Power', 'sub' => 'Festival Ready', 'tone' => 'accent'),
                            ),
                        ),
                        'prosperity' => array(
                            'label' => 'Prosperity Pack',
                            'badge' => '-25%',
                            'badgeTone' => 'pink',
                            'name' => 'Lakshmi Prosperity Global Gift Pack',
                            'price' => '₦26,250',
                            'was' => '₦35,000',
                            'save' => 'Save ₦8,750',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🌍', 'title' => '50% Off International Shagun Transfer', 'sub' => 'Send blessings to family abroad instantly', 'price' => '₦12,000', 'was' => '₦16,000', 'off' => '-25%'),
                                array('icon' => '🎬', 'title' => 'Streaming & Music Family Pass', 'sub' => '1-Month Bollywood & global entertainment', 'price' => '₦7,500', 'was' => '₦10,000', 'off' => '-25%'),
                                array('icon' => '🪔', 'title' => '25GB Data + Gold E-Greeting', 'sub' => 'Instant delivery with lotus mandala note', 'price' => '₦6,750', 'was' => '₦9,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Global', 'off' => '-50%', 'title' => 'Shagun FX', 'sub' => 'Half Fee', 'tone' => 'primary'),
                                array('tag' => 'Stream', 'off' => '-25%', 'title' => 'Family Pass', 'sub' => '30 Days', 'tone' => 'dark'),
                                array('tag' => 'Diwali', 'off' => '-25%', 'title' => '25GB + Lotus', 'sub' => 'Gold E-Card', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'LAKSHMI PROSPERITY & SHAGUN VAULT',
                    'season_tag' => '🪔 Light Over Darkness & Radiant Joy',
                    'title_pre' => 'Grow your festive Shagun pot, unlock ',
                    'title_hi' => 'radiant Diwali rewards.',
                    'pack_badge' => '🪔 Diwali Shagun Pack • Included',
                    'pack_discount' => '✨ Global Shagun 50% OFF',
                    'pack_title' => 'Lotus Prosperity Bonus Perks',
                    'pack_desc' => 'Every Diwali vault unlocks <em>50% off international Shagun transfers</em>, 30% off gift cards & zero-fee power.',
                    'pack_chips' => array('🪔 Shagun FX -50%', '🎁 Gift Cards -30%', '💡 Zero Power Fee'),
                    'vault_label' => 'Live Shagun Vault',
                    'vault_title' => 'Diwali Family & Prosperity Pot',
                    'goal' => 140000,
                    'match_pct' => 0.06,
                    'partner_label' => 'Family / Partner Share',
                    'partner_icon' => '🪔',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Family Pool', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Elder Lead', 'r' => 0.7),
                        array('key' => 'shagun', 'label' => '100% Shagun Gift', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Diwali Match', '+6% Bonus', true),
                        array('Shagun Pack', 'Up to 30% OFF', false),
                        array('Global FX', '50% OFF Fee', false),
                    ),
                    'card1_title' => 'SHAGUN HOST VAULT',
                    'card2_title' => 'DEEPAVALI GOLD PASS',
                    'modal_title' => 'Create Diwali Prosperity Vault',
                    'modal_default_name' => 'Diwali Family & Shagun Pot',
                ),
            ),

            'thanksgiving' => array(
                'd1' => array(
                    'badge' => 'Happy Harvest & Thanksgiving',
                    'charm' => 'leaf',
                    'garland_colors' => array('#d97706', '#ea580c', '#fbbf24', '#92400e'),
                    'glow_labels' => array('Autumn Amber', 'Harvest Gold', 'Fireside Dim'),
                    'burst_label' => 'Maple Embers',
                    'tip' => 'Click anywhere for warm autumn gold sparkles',
                ),
                'd2' => array(
                    'badge' => '🍂 Harvest & Thanksgiving • Gratitude Hampers',
                    'pill_off' => 'UP TO 25% OFF HARVEST PACKS',
                    'title_pre' => 'Share warmth & gratitude with ',
                    'title_hi' => 'Thanksgiving Harvest Hampers.',
                    'sub' => '3D golden autumn cornucopia & wrapped harvest crates: bundle family feast vouchers, zero-fee home power & travel data.',
                    'right_eyebrow' => '3D Autumn Cornucopia & Gift Crates',
                    'right_title' => 'Golden Harvest Gratitude Box',
                    'right_pill' => 'Feast Instant',
                    'sb_top' => 'HARVEST',
                    'sb_mid' => '25%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'GRATITUDE HARVEST PACK 🍂',
                    'guarantees' => array(
                        array('Feast Ready', 'Dining & Grocery Codes'),
                        array('Home Warmth', 'Zero-Fee Power & TV'),
                        array('Thank-You Card', 'Custom Gratitude Note'),
                    ),
                    'promos' => array(
                        array('href' => '/services/gift-cards.php', 'tag' => '25% OFF FX', 'title' => 'Feast & Dining Gift Cards', 'sub' => 'Uber, Chowdeck, Amazon'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 25% OFF', 'title' => 'Holiday Travel Data', 'sub' => 'Keep Family Connected'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO FEE', 'title' => 'Home Heat & Cable TV', 'sub' => 'Electricity + Sports/Movies'),
                        array('href' => '/web/Dashboard.php', 'tag' => 'FREE', 'title' => 'Partner Thank-You Transfers', 'sub' => 'Zero Local Transfer Fee'),
                    ),
                    'default_tier' => 'feast',
                    'tiers' => array(
                        'warm' => array(
                            'label' => 'Warm Harvest',
                            'badge' => '-20%',
                            'badgeTone' => 'gold',
                            'name' => 'Warm Harvest Starter Gift Box',
                            'price' => '₦9,600',
                            'was' => '₦12,000',
                            'save' => 'Save ₦2,400',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🍂', 'title' => '15GB Harvest Travel Data + Airtime', 'sub' => 'Stay connected on Thanksgiving journeys', 'price' => '₦4,400', 'was' => '₦5,500', 'off' => '-20%'),
                                array('icon' => '💡', 'title' => 'Zero-Fee Home Power Token', 'sub' => 'Cozy holiday hosting with zero service fee', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                                array('icon' => '🧡', 'title' => 'Gratitude E-Card + ₦500 Cashback', 'sub' => 'Warm autumn message + wallet bonus', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Travel', 'off' => '-20%', 'title' => '15GB + Voice', 'sub' => 'All Networks', 'tone' => 'primary'),
                                array('tag' => 'Cozy', 'off' => '0 Fee', 'title' => 'Home Power', 'sub' => 'Instant Token', 'tone' => 'dark'),
                                array('tag' => 'Thanks', 'off' => '+₦500', 'title' => 'Autumn Card', 'sub' => 'Bonus Credit', 'tone' => 'accent'),
                            ),
                        ),
                        'feast' => array(
                            'label' => 'Family Feast',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Golden Cornucopia Family Feast Box',
                            'price' => '₦18,750',
                            'was' => '₦25,000',
                            'save' => 'Save ₦6,250',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🦃', 'title' => 'Feast & Grocery Dining Voucher', 'sub' => 'Instant digital food & grocery gift code', 'price' => '₦8,250', 'was' => '₦11,000', 'off' => '-25%'),
                                array('icon' => '📺', 'title' => 'Cable TV Sports & Movie Bouquet', 'sub' => 'Game-day & family movies all weekend', 'price' => '₦5,250', 'was' => '₦7,000', 'off' => '-25%'),
                                array('icon' => '📶', 'title' => '25GB Family Data + ₦2,500 Airtime', 'sub' => 'Instant top-up across all lines', 'price' => '₦5,250', 'was' => '₦7,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Feast', 'off' => '-25%', 'title' => 'Dining Gift', 'sub' => 'Table Ready', 'tone' => 'primary'),
                                array('tag' => 'TV', 'off' => '-25%', 'title' => 'Game & Film', 'sub' => 'Cable Bouquet', 'tone' => 'dark'),
                                array('tag' => 'Family', 'off' => '-25%', 'title' => '25GB + ₦2.5k', 'sub' => 'All Networks', 'tone' => 'accent'),
                            ),
                        ),
                        'partner' => array(
                            'label' => 'Partner Thank-You',
                            'badge' => '-25%',
                            'badgeTone' => 'emerald',
                            'name' => 'Partner & Client Appreciation Box',
                            'price' => '₦24,000',
                            'was' => '₦32,000',
                            'save' => 'Save ₦8,000',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🎁', 'title' => '$15 Amazon / Apple Thank-You Card', 'sub' => 'Premium digital gift for clients or partners', 'price' => '₦10,500', 'was' => '₦14,000', 'off' => '-25%'),
                                array('icon' => '🤝', 'title' => 'Team Airtime & Data Credit', 'sub' => 'Distribute instant rewards to team lines', 'price' => '₦7,500', 'was' => '₦10,000', 'off' => '-25%'),
                                array('icon' => '🍂', 'title' => 'Custom Branded Gratitude Note', 'sub' => 'Copper-gold appreciation e-card', 'price' => '₦6,000', 'was' => '₦8,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Client', 'off' => '-25%', 'title' => '$15 Thank-You', 'sub' => 'Amazon / Apple', 'tone' => 'primary'),
                                array('tag' => 'Team', 'off' => '-25%', 'title' => 'Bulk Airtime', 'sub' => 'Instant Send', 'tone' => 'dark'),
                                array('tag' => 'Note', 'off' => '-25%', 'title' => 'Gold E-Card', 'sub' => 'Branded', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'HARVEST ABUNDANCE & FEAST VAULT',
                    'season_tag' => '🍂 Gratitude, Abundance & Warmth',
                    'title_pre' => 'Pool Thanksgiving feast funds, unlock ',
                    'title_hi' => 'golden harvest rewards.',
                    'pack_badge' => '🍂 Gratitude Gift Pack • Included',
                    'pack_discount' => '🦃 Dining & Bills 25% OFF',
                    'pack_title' => 'Autumn Harvest Perks',
                    'pack_desc' => 'Every Thanksgiving pot removes local transfer fees and unlocks <em>25% off dining gift cards, cable TV & family data</em>.',
                    'pack_chips' => array('🦃 Dining -25%', '📺 Cable & Power 0 Fee', '📶 Data -25%'),
                    'vault_label' => 'Live Harvest Pot',
                    'vault_title' => 'Family Feast & Gratitude Vault',
                    'goal' => 110000,
                    'match_pct' => 0.05,
                    'partner_label' => 'Family / Host Share',
                    'partner_icon' => '🍂',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Table Split', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Host Lead', 'r' => 0.7),
                        array('key' => 'gift', 'label' => '100% Feast Gift', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Harvest Match', '+5% Bonus', true),
                        array('Feast Hamper', 'Up to 25% OFF', false),
                        array('Local Splits', '₦0 Fee', false),
                    ),
                    'card1_title' => 'HARVEST HOST VAULT',
                    'card2_title' => 'GRATITUDE PASS',
                    'modal_title' => 'Create Thanksgiving Harvest Vault',
                    'modal_default_name' => 'Thanksgiving Feast & Gratitude Pot',
                ),
            ),

            'hanukkah' => array(
                'd1' => array(
                    'badge' => 'Chag Sameach · Happy Hanukkah',
                    'charm' => 'star_david',
                    'garland_colors' => array('#1d4ed8', '#38bdf8', '#fbbf24', '#e0f2fe'),
                    'glow_labels' => array('Eight Nights Glow', 'Sapphire Frost', 'Candlelight Calm'),
                    'burst_label' => 'Starlight Sparks',
                    'tip' => 'Click anywhere for sapphire & gold candlelight sparkles',
                ),
                'd2' => array(
                    'badge' => '🕎 Hanukkah • Eight Nights of Light',
                    'pill_off' => '8 NIGHTS OF GIFT & GELT DEALS',
                    'title_pre' => 'Celebrate eight bright nights with ',
                    'title_hi' => 'Hanukkah Gelt & Gift Packs.',
                    'sub' => '3D sculpted golden 9-branch Menorah, spinning sapphire dreidels & cobalt-silver gift boxes with instant digital vouchers.',
                    'right_eyebrow' => '3D Golden Menorah & Sapphire Dreidel',
                    'right_title' => 'Eight Nights Menorah Gift Box',
                    'right_pill' => 'Nightly Instant',
                    'sb_top' => '8 NIGHTS',
                    'sb_mid' => '25%',
                    'sb_bot' => 'OFF',
                    'hangtag' => 'CHAG SAMEACH GIFT BOX 🕎',
                    'guarantees' => array(
                        array('8-Night Instant', 'Delivered in Seconds'),
                        array('Gelt & Vouchers', 'Global Digital Codes'),
                        array('Light E-Card', 'Sapphire-Gold Note'),
                    ),
                    'promos' => array(
                        array('href' => '/services/gift-cards.php', 'tag' => '25% OFF FX', 'title' => 'Gelt & Global Gift Cards', 'sub' => 'Apple, Amazon, Bookstores'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'UP TO 25% OFF', 'title' => 'Eight-Night Data & Voice', 'sub' => 'Family Video Gatherings'),
                        array('href' => '/BillsAndAirtime.php', 'tag' => 'ZERO FEE', 'title' => 'Winter Power & Streaming', 'sub' => 'Instant Utility & TV'),
                        array('href' => '/web/Dashboard.php', 'tag' => '50% OFF FX', 'title' => 'Global Gelt Transfers', 'sub' => 'Instant Family Gifts'),
                    ),
                    'default_tier' => 'dreidel',
                    'tiers' => array(
                        'night1' => array(
                            'label' => 'Night 1 Spark',
                            'badge' => '-20%',
                            'badgeTone' => 'emerald',
                            'name' => 'First Night Candlelight Gift Pack',
                            'price' => '₦9,600',
                            'was' => '₦12,000',
                            'save' => 'Save ₦2,400',
                            'pct' => '20%',
                            'items' => array(
                                array('icon' => '🕎', 'title' => '15GB Family Video & Voice Pack', 'sub' => 'Light the menorah together across distances', 'price' => '₦4,400', 'was' => '₦5,500', 'off' => '-20%'),
                                array('icon' => '🪙', 'title' => '₦3,200 Gelt Cashback Voucher', 'sub' => 'Instant wallet credit gift', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                                array('icon' => '❄️', 'title' => 'Sapphire Star E-Card + Bonus', 'sub' => 'Custom Hanukkah greeting card', 'price' => '₦2,000', 'was' => '₦2,500', 'off' => '-20%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Night 1', 'off' => '-20%', 'title' => '15GB + Voice', 'sub' => 'Video Gather', 'tone' => 'primary'),
                                array('tag' => 'Gelt', 'off' => '-20%', 'title' => '₦3.2k Credit', 'sub' => 'Instant Gift', 'tone' => 'dark'),
                                array('tag' => 'Card', 'off' => 'Gift', 'title' => 'Sapphire Note', 'sub' => 'Chag Sameach', 'tone' => 'accent'),
                            ),
                        ),
                        'dreidel' => array(
                            'label' => 'Dreidel Family',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Eight Nights Dreidel & Gelt Hamper',
                            'price' => '₦18,750',
                            'was' => '₦25,000',
                            'save' => 'Save ₦6,250',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🎁', 'title' => '$12 Apple / Amazon Gelt Card', 'sub' => 'Instant digital code for family celebrations', 'price' => '₦8,250', 'was' => '₦11,000', 'off' => '-25%'),
                                array('icon' => '📶', 'title' => '30GB Eight-Night Data + Airtime', 'sub' => 'All networks instant credit', 'price' => '₦5,625', 'was' => '₦7,500', 'off' => '-25%'),
                                array('icon' => '💡', 'title' => 'Home Electricity + Streaming Pass', 'sub' => 'Zero-fee power token & family movies', 'price' => '₦4,875', 'was' => '₦6,500', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Gelt', 'off' => '-25%', 'title' => '$12 Voucher', 'sub' => 'Apple / Amazon', 'tone' => 'primary'),
                                array('tag' => '8 Nights', 'off' => '-25%', 'title' => '30GB + Voice', 'sub' => 'All Networks', 'tone' => 'dark'),
                                array('tag' => 'Home', 'off' => '0 Fee', 'title' => 'Power + Film', 'sub' => 'Instant Token', 'tone' => 'accent'),
                            ),
                        ),
                        'lights' => array(
                            'label' => 'Festival of Lights',
                            'badge' => '-25%',
                            'badgeTone' => 'gold',
                            'name' => 'Grand Festival of Lights Global Pack',
                            'price' => '₦24,000',
                            'was' => '₦32,000',
                            'save' => 'Save ₦8,000',
                            'pct' => '25%',
                            'items' => array(
                                array('icon' => '🌍', 'title' => '50% Off International Gelt Transfer', 'sub' => 'Send Hanukkah gifts abroad with half fees', 'price' => '₦11,250', 'was' => '₦15,000', 'off' => '-25%'),
                                array('icon' => '🪙', 'title' => '8-Night Rotating Digital Gift Codes', 'sub' => 'Curated streaming, music & gaming treats', 'price' => '₦7,500', 'was' => '₦10,000', 'off' => '-25%'),
                                array('icon' => '🕎', 'title' => '25GB Data + Sapphire Greeting', 'sub' => 'Instant multi-line delivery', 'price' => '₦5,250', 'was' => '₦7,000', 'off' => '-25%'),
                            ),
                            'peeks' => array(
                                array('tag' => 'Global', 'off' => '-50%', 'title' => 'Gelt Transfer', 'sub' => 'Half FX Fee', 'tone' => 'primary'),
                                array('tag' => '8 Nights', 'off' => '-25%', 'title' => 'Digital Treats', 'sub' => 'Music & Games', 'tone' => 'dark'),
                                array('tag' => 'Light', 'off' => '-25%', 'title' => '25GB + Card', 'sub' => 'Sapphire Note', 'tone' => 'accent'),
                            ),
                        ),
                    ),
                ),
                'd3' => array(
                    'live_pill' => 'EIGHT NIGHTS GELT & LIGHTS VAULT',
                    'season_tag' => '🕎 Eight Nights of Radiant Light',
                    'title_pre' => 'Pool 8-night gelt gifts, unlock ',
                    'title_hi' => 'sapphire Festival of Lights perks.',
                    'pack_badge' => '🕎 Eight Nights Pack • Included',
                    'pack_discount' => '🌍 Global Gelt 50% OFF',
                    'pack_title' => 'Starlight Gelt & Family Perks',
                    'pack_desc' => 'Every Hanukkah pot unlocks <em>50% off international gelt transfers</em>, 25% off gift vouchers & zero-fee winter utilities.',
                    'pack_chips' => array('🌍 Gelt FX -50%', '🎁 Gift Cards -25%', '💡 Zero Power Fee'),
                    'vault_label' => 'Live Eight-Night Vault',
                    'vault_title' => 'Hanukkah Gelt & Family Pot',
                    'goal' => 110000,
                    'match_pct' => 0.05,
                    'partner_label' => 'Family / Sibling Share',
                    'partner_icon' => '🕎',
                    'modes' => array(
                        array('key' => '50_50', 'label' => '50/50 Family Split', 'r' => 0.5),
                        array('key' => '70_30', 'label' => '70/30 Host Lead', 'r' => 0.7),
                        array('key' => 'gelt', 'label' => '100% Gelt Gift', 'r' => 1.0),
                    ),
                    'perks' => array(
                        array('Gelt Match', '+5% Bonus', true),
                        array('8-Night Pack', 'Up to 25% OFF', false),
                        array('FX Transfers', '50% OFF Fee', false),
                    ),
                    'card1_title' => 'MENORAH HOST VAULT',
                    'card2_title' => 'EIGHT NIGHTS PASS',
                    'modal_title' => 'Create Hanukkah Gelt Vault',
                    'modal_default_name' => 'Eight Nights Gelt & Family Pot',
                ),
            ),
        );

        return $specs[$slug] ?? null;
    }
}

if (!function_exists('bc_festive_bespoke_charm_svg')) {
    function bc_festive_bespoke_charm_svg($charm, $color, $uid) {
        switch ($charm) {
            case 'flag_ng':
                return '<svg viewBox="0 0 28 24" class="bcfx-charm-svg"><defs><linearGradient id="' . $uid . 'Ng" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#fff" stop-opacity=".45"/><stop offset="100%" stop-color="#000" stop-opacity=".22"/></linearGradient></defs><rect x="2" y="3" width="24" height="17" rx="3" fill="#fff" stroke="rgba(255,255,255,.55)" stroke-width="1"/><rect x="2" y="3" width="8" height="17" rx="2" fill="#008751"/><rect x="18" y="3" width="8" height="17" rx="2" fill="#008751"/><rect x="2" y="3" width="24" height="17" rx="3" fill="url(#' . $uid . 'Ng)"/></svg>';
            case 'crescent':
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><path d="M16 3a10 10 0 1 0 7 17.1A8 8 0 0 1 16 3z" fill="' . $color . '" stroke="#fde68a" stroke-width="1"/><polygon points="19,6 20,8.5 22.5,9 20.5,10.5 21,13 19,11.5 17,13 17.5,10.5 15.5,9 18,8.5" fill="#fde68a"/></svg>';
            case 'octagram':
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><rect x="5" y="5" width="16" height="16" rx="2" fill="' . $color . '" opacity=".9"/><rect x="5" y="5" width="16" height="16" rx="2" transform="rotate(45 13 13)" fill="' . $color . '" stroke="#fde68a" stroke-width="1"/><circle cx="13" cy="13" r="3" fill="#fff"/></svg>';
            case 'blossom':
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><circle cx="13" cy="7" r="4" fill="' . $color . '"/><circle cx="19" cy="12" r="4" fill="' . $color . '"/><circle cx="16.5" cy="18.5" r="4" fill="' . $color . '"/><circle cx="9.5" cy="18.5" r="4" fill="' . $color . '"/><circle cx="7" cy="12" r="4" fill="' . $color . '"/><circle cx="13" cy="13" r="3.2" fill="#fde68a"/></svg>';
            case 'sun':
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><circle cx="13" cy="13" r="6" fill="' . $color . '" stroke="#fde68a" stroke-width="1.2"/><path d="M13 2v3M13 21v3M2 13h3M21 13h3M5.2 5.2l2.2 2.2M18.6 18.6l2.2 2.2M20.8 5.2l-2.2 2.2M7.4 18.6l-2.2 2.2" stroke="#fde68a" stroke-width="1.6" stroke-linecap="round"/></svg>';
            case 'diya':
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><path d="M13 3c2.4 3.5 3.6 5.8 3.6 7.4a3.6 3.6 0 0 1-7.2 0C9.4 8.8 10.6 6.5 13 3z" fill="#fde68a"/><path d="M4 14h18c-1.4 4.8-4.7 7.5-9 7.5S5.4 18.8 4 14z" fill="' . $color . '" stroke="#fde68a" stroke-width="1"/></svg>';
            case 'leaf':
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><path d="M13 3l2.2 4.8 4.8-.8-2.2 4.4 4 2.6-4.5 1.8.7 3.8-4-2.2v5.6h-2v-5.6l-4 2.2.7-3.8L4.2 14l4-2.6L6 7l4.8.8z" fill="' . $color . '" stroke="#fde68a" stroke-width=".9"/></svg>';
            case 'star_david':
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><polygon points="13,3 22,18 4,18" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linejoin="round"/><polygon points="13,23 22,8 4,8" fill="none" stroke="#fde68a" stroke-width="1.6" stroke-linejoin="round"/></svg>';
            default:
                return '<svg viewBox="0 0 26 26" class="bcfx-charm-svg"><polygon points="13,2.5 16,9 23,10 18,14.8 19.2,22 13,18.5 6.8,22 8,14.8 3,10 10,9" fill="' . $color . '" stroke="#ffffff" stroke-width="1"/></svg>';
        }
    }
}

if (!function_exists('bc_festive_bespoke_art_svg')) {
    /**
     * Handcrafted glossy 3D SVG hero & crest illustrations for each of the 10 festivals.
     */
    function bc_festive_bespoke_art_svg($slug, $variant, $uid) {
        if ($variant === 'crest') {
            switch ($slug) {
                case 'nigeria_independence':
                    return '<svg viewBox="0 0 112 88" fill="none"><defs><linearGradient id="' . $uid . 'G" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#34d399"/><stop offset="50%" stop-color="#008751"/><stop offset="100%" stop-color="#064e3b"/></linearGradient></defs><path d="M22 14h68v34c0 18-17 29-34 34-17-5-34-16-34-34V14z" fill="url(#' . $uid . 'G)" stroke="#ffffff" stroke-width="2"/><rect x="44" y="16" width="24" height="62" fill="#ffffff" opacity=".95"/><path d="M56 31l3.6 7.4 8.2 1.2-5.9 5.8 1.4 8.2L56 49.7l-7.3 3.9 1.4-8.2-5.9-5.8 8.2-1.2z" fill="#fbbf24" stroke="#92400e" stroke-width=".9"/><path d="M10 66c12-10 22-8 32-2" stroke="#008751" stroke-width="5" stroke-linecap="round"/><path d="M102 66c-12-10-22-8-32-2" stroke="#ffffff" stroke-width="5" stroke-linecap="round"/></svg>';
                case 'ramadan':
                    return '<svg viewBox="0 0 112 88" fill="none"><circle cx="56" cy="44" r="32" fill="rgba(5,150,105,.25)" stroke="#fbbf24" stroke-width="1.4"/><path d="M62 18a26 26 0 1 0 18 44 20 20 0 0 1-18-44z" fill="#fbbf24"/><polygon points="73,30 76,37 83,38 78,43 79,50 73,46.5 67,50 68,43 63,38 70,37" fill="#34d399" stroke="#fde68a" stroke-width="1"/></svg>';
                case 'eid_fitr':
                    return '<svg viewBox="0 0 112 88" fill="none"><rect x="34" y="22" width="44" height="44" rx="5" fill="#0d9488" stroke="#fde68a" stroke-width="1.5"/><rect x="34" y="22" width="44" height="44" rx="5" transform="rotate(45 56 44)" fill="#a855f7" opacity=".82" stroke="#fbbf24" stroke-width="1.5"/><path d="M59 31a13 13 0 1 0 10 21 10 10 0 0 1-10-21z" fill="#fde68a"/></svg>';
                case 'easter':
                    return '<svg viewBox="0 0 112 88" fill="none"><ellipse cx="56" cy="46" rx="22" ry="30" fill="#8b5cf6" stroke="#fde68a" stroke-width="1.8"/><path d="M36 42c12-6 28 6 40 0M36 54c12-6 28 6 40 0" stroke="#10b981" stroke-width="4" stroke-linecap="round"/><ellipse cx="48" cy="34" rx="4" ry="8" fill="#fff" opacity=".45" transform="rotate(-15 48 34)"/></svg>';
                case 'africa_day':
                    return '<svg viewBox="0 0 112 88" fill="none"><circle cx="56" cy="44" r="31" fill="#064e3b" stroke="#fbbf24" stroke-width="2"/><circle cx="56" cy="44" r="24" fill="none" stroke="#dc2626" stroke-width="2.5" stroke-dasharray="6 4"/><path d="M46 24h20l8 12-5 9 4 10-12 18-7-10-6-14-8-9 6-16z" fill="#fbbf24" stroke="#ffffff" stroke-width="1.2"/></svg>';
                case 'eid_adha':
                    return '<svg viewBox="0 0 112 88" fill="none"><circle cx="56" cy="44" r="30" fill="#1e3a8a" stroke="#fbbf24" stroke-width="2"/><circle cx="56" cy="44" r="21" fill="none" stroke="#10b981" stroke-width="1.6"/><path d="M60 25a19 19 0 1 0 14 32 15 15 0 0 1-14-32z" fill="#fbbf24"/></svg>';
                case 'independence_midyear':
                    return '<svg viewBox="0 0 112 88" fill="none"><polygon points="56,10 66,33 91,36 72,53 77,78 56,65 35,78 40,53 21,36 46,33" fill="#2563eb" stroke="#ffffff" stroke-width="2"/><polygon points="56,22 62,36 78,38 66,49 69,64 56,56 43,64 46,49 34,38 50,36" fill="#ef4444"/></svg>';
                case 'diwali':
                    return '<svg viewBox="0 0 112 88" fill="none"><path d="M56 14c7 11 11 18 11 23a11 11 0 0 1-22 0c0-5 4-12 11-23z" fill="#fde68a"/><path d="M26 48h60c-4 15-15 24-30 24s-26-9-30-24z" fill="#db2777" stroke="#fbbf24" stroke-width="2"/><ellipse cx="56" cy="48" rx="30" ry="6" fill="#f59e0b"/></svg>';
                case 'thanksgiving':
                    return '<svg viewBox="0 0 112 88" fill="none"><circle cx="56" cy="44" r="28" fill="#7c2d12" stroke="#fbbf24" stroke-width="2"/><ellipse cx="56" cy="50" rx="22" ry="16" fill="#ea580c" stroke="#fde68a" stroke-width="1.4"/><ellipse cx="56" cy="50" rx="11" ry="16" fill="#f59e0b" opacity=".6"/><path d="M56 34c1-6 4-9 8-10" stroke="#a16207" stroke-width="3" stroke-linecap="round"/></svg>';
                case 'hanukkah':
                    return '<svg viewBox="0 0 112 88" fill="none"><polygon points="56,14 84,62 28,62" fill="rgba(56,189,248,.22)" stroke="#38bdf8" stroke-width="2.4" stroke-linejoin="round"/><polygon points="56,74 84,26 28,26" fill="rgba(251,191,36,.16)" stroke="#fbbf24" stroke-width="2.4" stroke-linejoin="round"/></svg>';
            }
        }

        // Full Hero Showcase 3D SVG scenes (340x250 viewBox)
        switch ($slug) {
            case 'nigeria_independence':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Aura" cx="50%" cy="45%" r="52%">
                            <stop offset="0%" stop-color="#10b981" stop-opacity=".42"/>
                            <stop offset="55%" stop-color="#ffffff" stop-opacity=".16"/>
                            <stop offset="100%" stop-color="#031810" stop-opacity="0"/>
                        </radialGradient>
                        <linearGradient id="' . $uid . 'Pole" x1="0" y1="0" x2="1" y2="0">
                            <stop offset="0%" stop-color="#fde68a"/><stop offset="45%" stop-color="#f59e0b"/><stop offset="100%" stop-color="#78350f"/>
                        </linearGradient>
                        <linearGradient id="' . $uid . 'Green" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#10b981"/><stop offset="45%" stop-color="#008751"/><stop offset="100%" stop-color="#044e32"/>
                        </linearGradient>
                        <linearGradient id="' . $uid . 'White" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#ffffff"/><stop offset="65%" stop-color="#f1f5f9"/><stop offset="100%" stop-color="#cbd5e1"/>
                        </linearGradient>
                        <linearGradient id="' . $uid . 'Shine" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#ffffff" stop-opacity=".48"/><stop offset="45%" stop-color="#ffffff" stop-opacity=".06"/><stop offset="100%" stop-color="#000000" stop-opacity=".22"/>
                        </linearGradient>
                        <linearGradient id="' . $uid . 'Gold" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#fef3c7"/><stop offset="50%" stop-color="#fbbf24"/><stop offset="100%" stop-color="#b45309"/>
                        </linearGradient>
                        <clipPath id="' . $uid . 'FlagClip">
                            <path d="M84,38 C126,22 164,54 206,38 C234,27 254,32 272,40 L272,134 C254,126 234,121 206,132 C164,148 126,116 84,132 Z"/>
                        </clipPath>
                    </defs>
                    <ellipse cx="172" cy="126" rx="145" ry="102" fill="url(#' . $uid . 'Aura)"/>
                    <!-- Subtle 3D Glossy Pedestal Shadow -->
                    <ellipse cx="170" cy="222" rx="122" ry="14" fill="rgba(0,0,0,0.45)"/>
                    <!-- Golden Flagpole & Finial -->
                    <rect x="76" y="28" width="8" height="192" rx="4" fill="url(#' . $uid . 'Pole)"/>
                    <circle cx="80" cy="24" r="9" fill="url(#' . $uid . 'Gold)" stroke="#fff" stroke-width="1.2"/>
                    <!-- Waving 3D Nigeria Green-White-Green Flag -->
                    <g class="bcfx-flag-wave" clip-path="url(#' . $uid . 'FlagClip)">
                        <rect x="84" y="20" width="64" height="140" fill="url(#' . $uid . 'Green)"/>
                        <rect x="148" y="20" width="62" height="140" fill="url(#' . $uid . 'White)"/>
                        <rect x="210" y="20" width="64" height="140" fill="url(#' . $uid . 'Green)"/>
                        <path d="M138,20 Q158,85 138,160 L156,160 Q176,85 156,20 Z" fill="rgba(0,0,0,0.14)"/>
                        <path d="M198,20 Q218,85 198,160 L218,160 Q238,85 218,20 Z" fill="rgba(255,255,255,0.28)"/>
                        <rect x="84" y="20" width="190" height="140" fill="url(#' . $uid . 'Shine)"/>
                    </g>
                    <path d="M84,38 C126,22 164,54 206,38 C234,27 254,32 272,40 L272,134 C254,126 234,121 206,132 C164,148 126,116 84,132 Z" fill="none" stroke="rgba(255,255,255,0.45)" stroke-width="1.5"/>
                    <!-- Left 3D Glossy Green Gift Box -->
                    <g transform="translate(88 152)">
                        <rect x="4" y="14" width="64" height="52" rx="9" fill="url(#' . $uid . 'Green)" stroke="rgba(255,255,255,.45)" stroke-width="1.3"/>
                        <rect x="0" y="6" width="72" height="15" rx="5" fill="#10b981" stroke="rgba(255,255,255,.55)" stroke-width="1.2"/>
                        <rect x="31" y="6" width="10" height="60" fill="url(#' . $uid . 'White)"/>
                        <path d="M36,6 C26,-8 14,-2 20,6 Z" fill="#ffffff"/><path d="M36,6 C46,-8 58,-2 52,6 Z" fill="#fbbf24"/>
                    </g>
                    <!-- Center Front 3D Glossy White & Gold Independence Gift Box -->
                    <g transform="translate(154 140)">
                        <rect x="6" y="16" width="76" height="62" rx="10" fill="url(#' . $uid . 'White)" stroke="rgba(255,255,255,.85)" stroke-width="1.5"/>
                        <rect x="0" y="6" width="88" height="17" rx="6" fill="#ffffff" stroke="#10b981" stroke-width="1.5"/>
                        <rect x="38" y="6" width="12" height="72" fill="url(#' . $uid . 'Green)"/>
                        <rect x="6" y="42" width="76" height="10" fill="url(#' . $uid . 'Gold)" opacity=".92"/>
                        <path d="M44,6 C32,-10 18,-2 25,6 Z" fill="#008751"/><path d="M44,6 C56,-10 70,-2 63,6 Z" fill="#fbbf24"/>
                        <circle cx="44" cy="6" r="5" fill="url(#' . $uid . 'Gold)"/>
                    </g>
                    <!-- Right 3D Emerald & Gold Gift Parcel -->
                    <g transform="translate(238 158)">
                        <rect x="4" y="12" width="56" height="48" rx="9" fill="#065f46" stroke="#34d399" stroke-width="1.3"/>
                        <rect x="0" y="4" width="64" height="14" rx="5" fill="#008751" stroke="#ffffff" stroke-width="1.2"/>
                        <rect x="27" y="4" width="10" height="56" fill="url(#' . $uid . 'Gold)"/>
                        <path d="M32,4 C24,-7 14,-2 19,4 Z" fill="#fbbf24"/><path d="M32,4 C40,-7 50,-2 45,4 Z" fill="#fde68a"/>
                    </g>
                    <!-- Floating Oct 1 Glossy Seal & Sparkles -->
                    <g transform="translate(278 44)">
                        <circle cx="0" cy="0" r="22" fill="url(#' . $uid . 'Green)" stroke="#ffffff" stroke-width="1.8"/>
                        <text x="0" y="-2" text-anchor="middle" fill="#fde68a" font-size="8.5" font-weight="900">OCT 1</text>
                        <text x="0" y="9" text-anchor="middle" fill="#ffffff" font-size="6.5" font-weight="800">NAIJA</text>
                    </g>
                    <circle cx="52" cy="86" r="3.5" fill="#fbbf24"/><circle cx="304" cy="112" r="4" fill="#ffffff"/><circle cx="256" cy="24" r="3" fill="#34d399"/>
                </svg>';

            case 'ramadan':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'R" cx="50%" cy="45%" r="55%"><stop offset="0%" stop-color="#fbbf24" stop-opacity=".35"/><stop offset="60%" stop-color="#059669" stop-opacity=".22"/><stop offset="100%" stop-color="#04141d" stop-opacity="0"/></radialGradient>
                        <linearGradient id="' . $uid . 'G" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#fef3c7"/><stop offset="50%" stop-color="#fbbf24"/><stop offset="100%" stop-color="#b45309"/></linearGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'R)"/>
                    <path d="M62 224V112C62 64 114 34 170 22c56 12 108 42 108 90v112" stroke="url(#' . $uid . 'G)" stroke-width="4" fill="rgba(6,78,59,0.28)"/>
                    <path d="M188 54a42 42 0 1 0 28 72 33 33 0 0 1-28-72z" fill="url(#' . $uid . 'G)"/>
                    <!-- Hanging Brass Fanous Lanterns -->
                    <g transform="translate(96 78)">
                        <line x1="20" y1="-28" x2="20" y2="8" stroke="#fde68a" stroke-width="1.8"/>
                        <polygon points="20,8 36,24 30,64 10,64 4,24" fill="rgba(5,150,105,0.72)" stroke="#fbbf24" stroke-width="2"/>
                        <ellipse cx="20" cy="40" rx="8" ry="14" fill="#fde68a" opacity=".88"/>
                    </g>
                    <g transform="translate(206 86)">
                        <line x1="20" y1="-34" x2="20" y2="8" stroke="#fde68a" stroke-width="1.8"/>
                        <polygon points="20,8 36,24 30,64 10,64 4,24" fill="rgba(30,58,138,0.75)" stroke="#fbbf24" stroke-width="2"/>
                        <ellipse cx="20" cy="40" rx="8" ry="14" fill="#fef3c7" opacity=".88"/>
                    </g>
                    <!-- Gift Parcel at Arch Base -->
                    <g transform="translate(132 162)">
                        <rect x="0" y="10" width="76" height="52" rx="9" fill="#065f46" stroke="#fbbf24" stroke-width="1.5"/>
                        <rect x="-4" y="2" width="84" height="14" rx="5" fill="#059669" stroke="#fde68a" stroke-width="1.4"/>
                        <rect x="33" y="2" width="10" height="60" fill="url(#' . $uid . 'G)"/>
                    </g>
                </svg>';

            case 'eid_fitr':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'E" cx="50%" cy="48%" r="52%"><stop offset="0%" stop-color="#f59e0b" stop-opacity=".35"/><stop offset="60%" stop-color="#0d9488" stop-opacity=".22"/><stop offset="100%" stop-color="#061b23" stop-opacity="0"/></radialGradient>
                        <linearGradient id="' . $uid . 'T" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#2dd4bf"/><stop offset="100%" stop-color="#0f766e"/></linearGradient>
                        <linearGradient id="' . $uid . 'P" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#c084fc"/><stop offset="100%" stop-color="#6b21a8"/></linearGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'E)"/>
                    <path d="M186 28a36 36 0 1 0 24 62 28 28 0 0 1-24-62z" fill="#fbbf24"/>
                    <polygon points="212,42 217,52 228,54 220,61 222,72 212,67 202,72 204,61 196,54 207,52" fill="#fde68a"/>
                    <!-- Stacked 3D Eidiya Gift Boxes -->
                    <g transform="translate(86 132)">
                        <rect x="0" y="14" width="84" height="68" rx="10" fill="url(#' . $uid . 'T)" stroke="#fde68a" stroke-width="1.6"/>
                        <rect x="-4" y="4" width="92" height="16" rx="5" fill="#14b8a6" stroke="#fff" stroke-width="1.3"/>
                        <rect x="37" y="4" width="10" height="78" fill="#fbbf24"/>
                    </g>
                    <g transform="translate(168 148)">
                        <rect x="0" y="12" width="84" height="60" rx="10" fill="url(#' . $uid . 'P)" stroke="#fde68a" stroke-width="1.6"/>
                        <rect x="-4" y="2" width="92" height="15" rx="5" fill="#a855f7" stroke="#fff" stroke-width="1.3"/>
                        <rect x="37" y="2" width="10" height="70" fill="#fde68a"/>
                    </g>
                    <g transform="translate(132 94)">
                        <rect x="0" y="10" width="76" height="48" rx="9" fill="#f59e0b" stroke="#fff" stroke-width="1.6"/>
                        <rect x="33" y="10" width="10" height="48" fill="#0d9488"/>
                        <path d="M38,10 C28,-4 16,2 22,10 Z" fill="#fde68a"/><path d="M38,10 C48,-4 60,2 54,10 Z" fill="#ffffff"/>
                    </g>
                </svg>';

            case 'easter':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Es" cx="50%" cy="48%" r="54%"><stop offset="0%" stop-color="#c084fc" stop-opacity=".35"/><stop offset="60%" stop-color="#10b981" stop-opacity=".2"/><stop offset="100%" stop-color="#130b29" stop-opacity="0"/></radialGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'Es)"/>
                    <!-- 3D Iridescent Easter Eggs -->
                    <g transform="rotate(-12 126 112)">
                        <ellipse cx="126" cy="112" rx="28" ry="40" fill="#a78bfa" stroke="#fff" stroke-width="1.6"/>
                        <path d="M100 108c16-8 36 8 52 0" stroke="#fde68a" stroke-width="4" stroke-linecap="round"/>
                    </g>
                    <g transform="rotate(14 214 112)">
                        <ellipse cx="214" cy="112" rx="28" ry="40" fill="#34d399" stroke="#fff" stroke-width="1.6"/>
                        <path d="M188 118c16-8 36 8 52 0" stroke="#f472b6" stroke-width="4" stroke-linecap="round"/>
                    </g>
                    <ellipse cx="170" cy="100" rx="32" ry="45" fill="#fbbf24" stroke="#fff" stroke-width="2"/>
                    <path d="M140 96c18-10 42 10 60 0M140 112c18-10 42 10 60 0" stroke="#8b5cf6" stroke-width="4.5" stroke-linecap="round"/>
                    <ellipse cx="158" cy="82" rx="6" ry="11" fill="#fff" opacity=".42" transform="rotate(-18 158 82)"/>
                    <!-- 3D Woven Golden Basket -->
                    <path d="M84 140h172l-22 68c-4 10-12 14-24 14H130c-12 0-20-4-24-14l-22-68z" fill="#b45309" stroke="#fde68a" stroke-width="2"/>
                    <rect x="76" y="130" width="188" height="18" rx="9" fill="#d97706" stroke="#fef3c7" stroke-width="1.8"/>
                    <path d="M100 166h140M108 188h124" stroke="#fde68a" stroke-width="2" stroke-dasharray="10 8" opacity=".65"/>
                </svg>';

            case 'africa_day':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Af" cx="50%" cy="48%" r="54%"><stop offset="0%" stop-color="#f59e0b" stop-opacity=".35"/><stop offset="60%" stop-color="#059669" stop-opacity=".22"/><stop offset="100%" stop-color="#0b1610" stop-opacity="0"/></radialGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'Af)"/>
                    <ellipse cx="170" cy="116" rx="108" ry="38" stroke="#059669" stroke-width="4" transform="rotate(-14 170 116)"/>
                    <ellipse cx="170" cy="116" rx="108" ry="38" stroke="#dc2626" stroke-width="3" transform="rotate(14 170 116)"/>
                    <circle cx="170" cy="116" r="56" fill="#064e3b" stroke="#fbbf24" stroke-width="2.5"/>
                    <path d="M148 76h42l16 24-10 18 8 20-24 34-14-20-12-26-16-18 10-32z" fill="#fbbf24" stroke="#ffffff" stroke-width="1.8"/>
                    <!-- Kente Gift Boxes -->
                    <g transform="translate(82 162)">
                        <rect x="0" y="10" width="66" height="50" rx="8" fill="#059669" stroke="#fde68a" stroke-width="1.4"/>
                        <rect x="28" y="10" width="10" height="50" fill="#fbbf24"/>
                    </g>
                    <g transform="translate(192 162)">
                        <rect x="0" y="10" width="66" height="50" rx="8" fill="#dc2626" stroke="#fde68a" stroke-width="1.4"/>
                        <rect x="28" y="10" width="10" height="50" fill="#fbbf24"/>
                    </g>
                </svg>';

            case 'eid_adha':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Ea" cx="50%" cy="46%" r="54%"><stop offset="0%" stop-color="#d97706" stop-opacity=".34"/><stop offset="60%" stop-color="#1d4ed8" stop-opacity=".26"/><stop offset="100%" stop-color="#08142b" stop-opacity="0"/></radialGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'Ea)"/>
                    <path d="M90 218V116c0-46 38-74 80-88 42 14 80 42 80 88v102" fill="rgba(29,78,216,0.28)" stroke="#fbbf24" stroke-width="3.2"/>
                    <path d="M180 56a28 28 0 1 0 20 48 22 22 0 0 1-20-48z" fill="#fbbf24"/>
                    <g transform="translate(122 146)">
                        <rect x="0" y="14" width="96" height="62" rx="10" fill="#1e40af" stroke="#fde68a" stroke-width="1.6"/>
                        <rect x="-4" y="4" width="104" height="16" rx="5" fill="#2563eb" stroke="#fbbf24" stroke-width="1.5"/>
                        <rect x="42" y="4" width="12" height="72" fill="#fbbf24"/>
                    </g>
                </svg>';

            case 'independence_midyear':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Im" cx="50%" cy="46%" r="54%"><stop offset="0%" stop-color="#3b82f6" stop-opacity=".35"/><stop offset="60%" stop-color="#ef4444" stop-opacity=".22"/><stop offset="100%" stop-color="#071029" stop-opacity="0"/></radialGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'Im)"/>
                    <!-- Firework Starbursts -->
                    <circle cx="84" cy="72" r="24" stroke="#ef4444" stroke-width="2" stroke-dasharray="3 6"/>
                    <circle cx="256" cy="70" r="26" stroke="#fde68a" stroke-width="2" stroke-dasharray="3 6"/>
                    <!-- 3D Liberty Star Shield -->
                    <path d="M114 52h112v62c0 34-28 54-56 64-28-10-56-30-56-64V52z" fill="#1d4ed8" stroke="#ffffff" stroke-width="2.5"/>
                    <path d="M114 114h112c-4 30-30 50-56 64-26-14-52-34-56-64z" fill="#ef4444" opacity=".9"/>
                    <polygon points="170,66 180,89 205,92 186,109 191,134 170,121 149,134 154,109 135,92 160,89" fill="#ffffff" stroke="#fde68a" stroke-width="1.5"/>
                </svg>';

            case 'diwali':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Dw" cx="50%" cy="48%" r="54%"><stop offset="0%" stop-color="#f59e0b" stop-opacity=".42"/><stop offset="60%" stop-color="#db2777" stop-opacity=".24"/><stop offset="100%" stop-color="#160721" stop-opacity="0"/></radialGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'Dw)"/>
                    <!-- Lotus Rangoli Mandala -->
                    <circle cx="170" cy="124" r="78" stroke="#db2777" stroke-width="3" stroke-dasharray="10 8"/>
                    <circle cx="170" cy="124" r="56" stroke="#fbbf24" stroke-width="2.5" stroke-dasharray="6 6"/>
                    <!-- 3D Brass Diya Oil Lamp -->
                    <path d="M170 46c11 18 17 29 17 38a17 17 0 0 1-34 0c0-9 6-20 17-38z" fill="#fde68a"/>
                    <path d="M170 58c6 10 9 16 9 22a9 9 0 0 1-18 0c0-6 3-12 9-22z" fill="#f97316"/>
                    <path d="M102 126h136c-10 34-34 54-68 54s-58-20-68-54z" fill="#b45309" stroke="#fde68a" stroke-width="2.2"/>
                    <ellipse cx="170" cy="126" rx="68" ry="14" fill="#f59e0b" stroke="#fef3c7" stroke-width="1.8"/>
                    <!-- Flanking Mithai Boxes -->
                    <rect x="64" y="168" width="60" height="44" rx="8" fill="#db2777" stroke="#fde68a" stroke-width="1.4"/>
                    <rect x="216" y="168" width="60" height="44" rx="8" fill="#7c3aed" stroke="#fde68a" stroke-width="1.4"/>
                </svg>';

            case 'thanksgiving':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Tk" cx="50%" cy="48%" r="54%"><stop offset="0%" stop-color="#f59e0b" stop-opacity=".38"/><stop offset="60%" stop-color="#ea580c" stop-opacity=".22"/><stop offset="100%" stop-color="#1b0e06" stop-opacity="0"/></radialGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'Tk)"/>
                    <!-- 3D Golden Cornucopia Horn -->
                    <path d="M88 164C92 92 148 56 236 48c-22 24-28 52-18 82 10 30-16 66-70 72-38 4-62-12-60-38z" fill="#b45309" stroke="#fde68a" stroke-width="2.2"/>
                    <!-- 3D Autumn Pumpkins & Harvest Gifts -->
                    <ellipse cx="196" cy="158" rx="34" ry="26" fill="#ea580c" stroke="#fde68a" stroke-width="1.8"/>
                    <ellipse cx="196" cy="158" rx="16" ry="26" fill="#f59e0b" opacity=".55"/>
                    <ellipse cx="144" cy="170" rx="26" ry="20" fill="#d97706" stroke="#fef3c7" stroke-width="1.6"/>
                    <g transform="translate(226 142)">
                        <rect x="0" y="10" width="58" height="48" rx="8" fill="#92400e" stroke="#fbbf24" stroke-width="1.5"/>
                        <rect x="24" y="10" width="10" height="48" fill="#fbbf24"/>
                    </g>
                </svg>';

            case 'hanukkah':
                return '<svg class="bcfx-art-svg" viewBox="0 0 340 250" fill="none">
                    <defs>
                        <radialGradient id="' . $uid . 'Hk" cx="50%" cy="46%" r="54%"><stop offset="0%" stop-color="#38bdf8" stop-opacity=".35"/><stop offset="60%" stop-color="#1d4ed8" stop-opacity=".25"/><stop offset="100%" stop-color="#06122e" stop-opacity="0"/></radialGradient>
                    </defs>
                    <ellipse cx="170" cy="126" rx="140" ry="100" fill="url(#' . $uid . 'Hk)"/>
                    <!-- 3D Golden 9-Branch Menorah -->
                    <rect x="128" y="198" width="84" height="12" rx="6" fill="#fbbf24" stroke="#fef3c7" stroke-width="1.3"/>
                    <rect x="166" y="64" width="8" height="136" fill="#f59e0b"/>
                    <path d="M90 88v24c0 24 36 42 80 42s80-18 80-42V88" stroke="#fbbf24" stroke-width="5" fill="none" stroke-linecap="round"/>
                    <path d="M110 88v20c0 18 27 32 60 32s60-14 60-32V88" stroke="#fde68a" stroke-width="4" fill="none" stroke-linecap="round"/>
                    <path d="M130 88v16c0 12 18 22 40 22s40-10 40-22V88" stroke="#fbbf24" stroke-width="4" fill="none" stroke-linecap="round"/>
                    <path d="M150 88v12c0 6 9 12 20 12s20-6 20-12V88" stroke="#fde68a" stroke-width="3.5" fill="none" stroke-linecap="round"/>
                    <!-- 9 Candle Flames -->
                    <circle cx="90" cy="78" r="5" fill="#fde68a"/><circle cx="110" cy="78" r="5" fill="#fde68a"/>
                    <circle cx="130" cy="78" r="5" fill="#fde68a"/><circle cx="150" cy="78" r="5" fill="#fde68a"/>
                    <circle cx="170" cy="54" r="6.5" fill="#ffffff" stroke="#fbbf24" stroke-width="2"/>
                    <circle cx="190" cy="78" r="5" fill="#fde68a"/><circle cx="210" cy="78" r="5" fill="#fde68a"/>
                    <circle cx="230" cy="78" r="5" fill="#fde68a"/><circle cx="250" cy="78" r="5" fill="#fde68a"/>
                    <!-- Sapphire Gift Box -->
                    <g transform="translate(242 154)">
                        <rect x="0" y="10" width="56" height="46" rx="8" fill="#1d4ed8" stroke="#38bdf8" stroke-width="1.5"/>
                        <rect x="23" y="10" width="10" height="46" fill="#fbbf24"/>
                    </g>
                </svg>';
        }
        return '';
    }
}

if (!function_exists('bc_festive_render_bespoke_layers')) {
    /**
     * Render bespoke cultural 3D layers for all remaining festivals.
     */
    function bc_festive_render_bespoke_layers($festival, $design, $mode) {
        $slug = (string)($festival['slug'] ?? '');
        $spec = bc_festive_bespoke_spec($slug);
        if (!$spec) return '';

        $brand_upper = bc_festive_brand_upper($slug);
        $uid = 'bcfx' . preg_replace('/[^a-z0-9]/i', '', $slug) . '_' . substr(md5($slug . $design . $mode), 0, 6);
        $headline = $festival['headline'] ?? $festival['name'];
        $subline = $festival['subline'] ?? ($festival['tagline'] ?? '');
        $region = $festival['region'] ?? 'Worldwide';

        ob_start();
        if ($design === 'design_1'):
            $d1 = $spec['d1'];
            $gcolors = $d1['garland_colors'];
            $charm_points = array(70, 165, 260, 355, 450, 545, 640, 735, 830, 925, 1020, 1115, 1210, 1305, 1390);
            ?>
            <div class="bcfx-d1-garland" aria-hidden="true">
                <svg class="bcfx-d1-garland-svg" viewBox="0 0 1440 120" preserveAspectRatio="none">
                    <path d="M-20,6 Q180,86 360,26 T720,44 T1080,26 T1460,52" fill="none" stroke="rgba(255,255,255,0.42)" stroke-width="2"/>
                    <path d="M-20,16 Q160,64 380,46 T760,66 T1140,42 T1460,62" fill="none" stroke="rgba(251,191,36,0.34)" stroke-width="1.5"/>
                    <?php foreach ($charm_points as $idx => $px):
                        $col = $gcolors[$idx % count($gcolors)];
                        $py = ($idx % 2 === 0) ? 54 : 66;
                        $delay = number_format(($idx % 5) * 0.32, 2) . 's';
                    ?>
                        <g transform="translate(<?php echo $px; ?>, <?php echo $py; ?>)">
                            <circle class="bcfx-d1-bulb" cx="0" cy="0" r="4.5" fill="<?php echo bc_festive_e($col); ?>" style="animation-delay:<?php echo $delay; ?>"/>
                            <circle cx="0" cy="0" r="1.8" fill="#ffffff" opacity=".9"/>
                        </g>
                    <?php endforeach; ?>
                </svg>
                <div class="bcfx-d1-charms-row">
                    <?php for ($ci = 0; $ci < 8; $ci++):
                        $col = $gcolors[$ci % count($gcolors)];
                        $delay = number_format($ci * 0.28, 2) . 's';
                    ?>
                        <span class="bcfx-d1-charm" style="animation-delay:<?php echo $delay; ?>">
                            <?php echo bc_festive_bespoke_charm_svg($d1['charm'], $col, $uid . 'c' . $ci); ?>
                        </span>
                    <?php endfor; ?>
                </div>
            </div>

            <div class="bcfx-d1-crest-float bcfx-d1-crest-float--left" aria-hidden="true">
                <?php echo bc_festive_bespoke_art_svg($slug, 'crest', $uid . 'L'); ?>
            </div>
            <div class="bcfx-d1-crest-float bcfx-d1-crest-float--right" aria-hidden="true">
                <?php echo bc_festive_bespoke_art_svg($slug, 'crest', $uid . 'R'); ?>
            </div>

            <div class="bcfx-d1-ambient-glow" aria-hidden="true"></div>
            <div class="bc-festive-hud bcfx-d1-banner">
                <div class="bc-festive-pill" title="<?php echo bc_festive_e($subline); ?>">
                    <span class="bc-festive-pill-icon" aria-hidden="true"><?php echo bc_festive_bespoke_charm_svg($d1['charm'], $gcolors[0], $uid . 'P'); ?></span>
                    <span class="bc-festive-pill-copy">
                        <strong class="bc-festive-pill-title"><?php echo bc_festive_e($headline); ?></strong>
                        <span class="bc-festive-pill-meta"><?php echo bc_festive_e($region); ?> · <?php echo bc_festive_e($subline); ?></span>
                    </span>
                    <?php if ($mode !== 'preview'): ?>
                        <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($mode !== 'preview'): ?>
                <div class="bc-val-hud bcfx-hud" role="toolbar" aria-label="<?php echo bc_festive_e($festival['name']); ?> Controls" data-bcfx-glow-names="<?php echo bc_festive_e(json_encode($d1['glow_labels'])); ?>">
                    <button type="button" class="bc-val-hud-btn" data-bcfx-action="glow">
                        <span class="bc-val-hud-dot" aria-hidden="true"></span>
                        <span>Glow: <strong data-bcfx-glow-label="1"><?php echo bc_festive_e($d1['glow_labels'][0]); ?></strong></span>
                    </button>
                    <button type="button" class="bc-val-hud-btn" data-bcfx-action="burst"><?php echo bc_festive_e($d1['burst_label']); ?></button>
                    <button type="button" class="bc-val-hud-btn" data-bcfx-action="dim" data-bcfx-dim-label="1">Dim</button>
                    <span class="bc-val-hud-tip"><?php echo bc_festive_e($d1['tip']); ?></span>
                    <button type="button" class="bc-festive-close bc-val-hud-close" aria-label="Hide celebration" data-bc-festive-close="1">&times;</button>
                </div>
            <?php else: ?>
                <div class="bc-val-preview-pill bcfx-preview-pill">
                    <span><?php echo bc_festive_e($d1['badge']); ?> &bull; <?php echo bc_festive_e($d1['tip']); ?></span>
                </div>
            <?php endif; ?>

        <?php elseif ($design === 'design_2'):
            $d2 = $spec['d2'];
            $tiers = $d2['tiers'];
            $def_key = $d2['default_tier'];
            $default_tier = $tiers[$def_key] ?? reset($tiers);
            ?>
            <div class="bcfx-ambient-glow" aria-hidden="true"></div>
            <div class="bc-val2-shell bcfx-d2-shell" data-bcfx-tiers="<?php echo bc_festive_e(json_encode($tiers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>">
                <div class="bc-val2-hero-grid">
                    <!-- LEFT COLUMN: Glossy Cultural Gift Pack & Tier Selector -->
                    <div class="bc-val2-card bc-val2-card--left bcfx-gloss-card">
                        <div class="bc-val2-card-head">
                            <span class="bc-val2-badge bcfx-badge"><?php echo bc_festive_e($d2['badge']); ?></span>
                            <span class="bc-val2-pill-off bcfx-pill-off"><?php echo bc_festive_e($d2['pill_off']); ?></span>
                        </div>
                        <h1 class="bc-val2-title bcfx-title"><?php echo bc_festive_e($d2['title_pre']); ?><span><?php echo bc_festive_e($d2['title_hi']); ?></span></h1>
                        <p class="bc-val2-sub"><?php echo bc_festive_e($d2['sub']); ?></p>

                        <div class="bc-val2-tier-tabs" role="tablist" aria-label="<?php echo bc_festive_e($festival['name']); ?> Gift Pack Tiers">
                            <?php foreach ($tiers as $tk => $tv): ?>
                                <button type="button"
                                        class="bc-val2-tier-btn bcfx-tier-btn<?php echo $tk === $def_key ? ' is-active' : ''; ?>"
                                        data-bcfx-tier="<?php echo bc_festive_e($tk); ?>"
                                        role="tab"
                                        aria-selected="<?php echo $tk === $def_key ? 'true' : 'false'; ?>">
                                    <span class="bc-val2-tier-top">
                                        <strong><?php echo bc_festive_e($tv['label']); ?></strong>
                                        <span class="bc-val2-tier-off bc-val2-tier-off--<?php echo bc_festive_e($tv['badgeTone']); ?>"><?php echo bc_festive_e($tv['badge']); ?></span>
                                    </span>
                                    <span class="bc-val2-tier-price"><?php echo bc_festive_e($tv['price']); ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>

                        <div class="bc-val2-items" data-bcfx-items="1">
                            <?php foreach ($default_tier['items'] as $it): ?>
                                <div class="bc-val2-item bcfx-item">
                                    <span class="bc-val2-item-ico" aria-hidden="true"><?php echo $it['icon']; ?></span>
                                    <div class="bc-val2-item-copy">
                                        <div class="bc-val2-item-title"><?php echo bc_festive_e($it['title']); ?></div>
                                        <div class="bc-val2-item-sub"><?php echo bc_festive_e($it['sub']); ?></div>
                                    </div>
                                    <div class="bc-val2-item-nums">
                                        <strong><?php echo bc_festive_e($it['price']); ?></strong>
                                        <span><?php echo bc_festive_e($it['was']); ?></span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="bc-val2-footer">
                            <div>
                                <div class="bc-val2-foot-label">Pack Total (<span data-bcfx-save="1"><?php echo bc_festive_e($default_tier['save']); ?></span>)</div>
                                <div class="bc-val2-foot-price">
                                    <strong data-bcfx-price="1"><?php echo bc_festive_e($default_tier['price']); ?></strong>
                                    <del data-bcfx-was="1"><?php echo bc_festive_e($default_tier['was']); ?></del>
                                </div>
                            </div>
                            <div class="bc-val2-actions">
                                <button type="button" class="bc-val2-btn-ghost" data-bcfx-open-modal="customize">Customize</button>
                                <button type="button" class="bc-val2-btn-cta bcfx-btn-cta" data-bcfx-open-modal="claim">
                                    Claim <span data-bcfx-pct="1"><?php echo bc_festive_e($default_tier['pct']); ?></span> Off &rarr;
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- RIGHT COLUMN: Glossy 3D Cultural Showcase -->
                    <div class="bc-val2-card bc-val2-card--right bcfx-gloss-card">
                        <div class="bc-val2-card-head">
                            <div>
                                <div class="bc-val2-eyebrow-pink bcfx-eyebrow"><?php echo bc_festive_e($d2['right_eyebrow']); ?></div>
                                <h2 class="bc-val2-pack-title" data-bcfx-packname="1"><?php echo bc_festive_e($default_tier['name']); ?></h2>
                            </div>
                            <span class="bc-val2-instant-pill bcfx-instant-pill"><?php echo bc_festive_e($d2['right_pill']); ?></span>
                        </div>

                        <div class="bcfx-showcase-stage">
                            <div class="bc-val2-starburst bcfx-starburst" aria-hidden="true">
                                <span><?php echo bc_festive_e($d2['sb_top']); ?></span>
                                <strong data-bcfx-pct-badge="1"><?php echo bc_festive_e($default_tier['pct']); ?></strong>
                                <span><?php echo bc_festive_e($d2['sb_bot']); ?></span>
                            </div>

                            <div class="bcfx-hero-art-wrap">
                                <?php echo bc_festive_bespoke_art_svg($slug, 'hero', $uid . 'H'); ?>
                            </div>

                            <div class="bcfx-peeks-strip" data-bcfx-peeks="1">
                                <?php foreach ($default_tier['peeks'] as $pk_idx => $pk): ?>
                                    <div class="bcfx-peek-card bcfx-peek-tone--<?php echo bc_festive_e($pk['tone']); ?>">
                                        <div class="bc-val2-peek-top">
                                            <span><?php echo bc_festive_e($pk['tag']); ?></span>
                                            <em><?php echo bc_festive_e($pk['off']); ?></em>
                                        </div>
                                        <strong><?php echo bc_festive_e($pk['title']); ?></strong>
                                        <small><?php echo bc_festive_e($pk['sub']); ?></small>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="bcfx-hangtag"><?php echo bc_festive_e($brand_upper . ' • ' . $d2['hangtag']); ?></div>
                        </div>

                        <div class="bc-val2-guarantees">
                            <?php foreach ($d2['guarantees'] as $g): ?>
                                <div><strong><?php echo bc_festive_e($g[0]); ?></strong><span><?php echo bc_festive_e($g[1]); ?></span></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Discounted Services Showcase Bar -->
                <div class="bc-val2-services-bar">
                    <?php foreach ($d2['promos'] as $pr): ?>
                        <a href="<?php echo bc_festive_e($pr['href']); ?>" class="bc-val2-svc-chip bcfx-svc-chip">
                            <span class="bc-val2-svc-tag"><?php echo bc_festive_e($pr['tag']); ?></span>
                            <strong><?php echo bc_festive_e($pr['title']); ?></strong>
                            <span><?php echo bc_festive_e($pr['sub']); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <?php if ($mode !== 'preview'): ?>
                    <div class="bc-val-hud bcfx-hud" role="toolbar" aria-label="<?php echo bc_festive_e($festival['name']); ?> Hero Controls">
                        <button type="button" class="bc-val-hud-btn" data-bcfx-action="burst">Celebration Burst</button>
                        <button type="button" class="bc-val-hud-btn" data-bcfx-action="dim" data-bcfx-dim-label="1">Dim</button>
                        <button type="button" class="bc-festive-close bc-val-hud-close" aria-label="Restore default hero" data-bc-festive-close="1">&times;</button>
                    </div>
                <?php endif; ?>

                <div class="bc-val2-modal" data-bcfx-modal="1" hidden>
                    <div class="bc-val2-modal-backdrop" data-bcfx-close-modal="1"></div>
                    <div class="bc-val2-modal-card" role="dialog" aria-modal="true">
                        <button type="button" class="bc-val2-modal-x" data-bcfx-close-modal="1" aria-label="Close modal">&times;</button>
                        <span class="bc-val2-badge bcfx-badge"><?php echo bc_festive_e($d2['badge']); ?></span>
                        <h3 data-bcfx-modal-title="1">Claim <?php echo bc_festive_e($default_tier['name']); ?></h3>
                        <p class="bc-val2-modal-sub">Lock in <strong data-bcfx-modal-pct="1"><?php echo bc_festive_e($default_tier['pct']); ?> OFF</strong> and deliver this celebration pack instantly.</p>
                        <div class="bc-val2-modal-field">
                            <label>Recipient Phone or Email</label>
                            <input type="text" placeholder="e.g. 0803 123 4567 or recipient@email.com">
                        </div>
                        <div class="bc-val2-modal-field">
                            <label>Celebration Note</label>
                            <textarea rows="2" placeholder="<?php echo bc_festive_e($festival['headline']); ?>! Enjoy this gift pack."></textarea>
                        </div>
                        <div class="bc-val2-modal-actions">
                            <a href="/BillsAndAirtime.php" class="bc-val2-btn-cta bcfx-btn-cta">Continue to Instant Checkout &rarr;</a>
                        </div>
                    </div>
                </div>
            </div>

        <?php else:
            $d3 = $spec['d3'];
            $goal = (int)$d3['goal'];
            $match_pct = (float)$d3['match_pct'];
            $init_contrib = 50000;
            $init_host = 50000;
            $init_partner = 50000;
            $init_match = (int)round(($init_host + $init_partner) * $match_pct);
            $init_total = $init_host + $init_partner + $init_match;
            $init_pct = min(100, (int)round(($init_total / max(1, $goal)) * 100));
            ?>
            <div class="bcfx-ambient-glow bcfx-ambient-glow--d3" aria-hidden="true"></div>
            <div class="bc-val3-shell bcfx-d3-shell" data-bcfx-d3-goal="<?php echo $goal; ?>" data-bcfx-d3-match="<?php echo $match_pct; ?>">
                <div class="bc-val3-hero-grid">
                    <!-- LEFT COLUMN: 3D Crest Pack + Interactive Celebration Vault Builder -->
                    <div class="bc-val3-card bc-val3-card--left bcfx-gloss-card">
                        <div class="bc-val3-head-row">
                            <span class="bc-val3-live-pill bcfx-live-pill"><i aria-hidden="true"></i> <?php echo bc_festive_e($d3['live_pill']); ?></span>
                            <span class="bc-val3-season-tag bcfx-season-tag"><?php echo bc_festive_e($d3['season_tag']); ?></span>
                        </div>
                        <h1 class="bc-val3-title bcfx-d3-title"><?php echo bc_festive_e($d3['title_pre']); ?><span><?php echo bc_festive_e($d3['title_hi']); ?></span></h1>

                        <div class="bc-val3-giftpack bcfx-giftpack">
                            <div class="bc-val3-giftpack-top">
                                <span class="bc-val3-gp-badge"><?php echo bc_festive_e($d3['pack_badge']); ?></span>
                                <span class="bc-val3-gp-discount"><?php echo bc_festive_e($d3['pack_discount']); ?></span>
                            </div>
                            <div class="bc-val3-giftpack-body">
                                <div class="bc-val3-gp-art" aria-hidden="true">
                                    <?php echo bc_festive_bespoke_art_svg($slug, 'crest', $uid . 'Cr'); ?>
                                </div>
                                <div class="bc-val3-gp-copy">
                                    <strong><?php echo bc_festive_e($d3['pack_title']); ?></strong>
                                    <p><?php echo $d3['pack_desc']; ?></p>
                                    <div class="bc-val3-gp-chips">
                                        <?php foreach ($d3['pack_chips'] as $ch): ?>
                                            <span><?php echo bc_festive_e($ch); ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="bc-val3-builder">
                            <div class="bc-val3-builder-head">
                                <span>Your Celebration Contribution</span>
                                <strong data-bcfx-d3-amt="1">₦50,000</strong>
                            </div>
                            <div class="bc-val3-presets">
                                <button type="button" class="bc-val3-preset" data-bcfx-d3-preset="10000">₦10,000</button>
                                <button type="button" class="bc-val3-preset" data-bcfx-d3-preset="25000">₦25,000</button>
                                <button type="button" class="bc-val3-preset is-active" data-bcfx-d3-preset="50000">₦50,000</button>
                                <button type="button" class="bc-val3-preset" data-bcfx-d3-preset="100000">₦100,000</button>
                            </div>
                            <input type="range" class="bc-val3-slider bcfx-slider" min="5000" max="250000" step="2500" value="50000" data-bcfx-d3-slider="1" aria-label="Celebration vault amount in Naira">

                            <div class="bc-val3-modes">
                                <?php foreach ($d3['modes'] as $mi => $md): ?>
                                    <button type="button"
                                            class="bc-val3-mode<?php echo $mi === 0 ? ' is-active' : ''; ?>"
                                            data-bcfx-d3-mode="<?php echo bc_festive_e($md['key']); ?>"
                                            data-bcfx-d3-ratio="<?php echo bc_festive_e($md['r']); ?>">
                                        <?php echo bc_festive_e($md['label']); ?>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="bc-val3-ctas">
                            <button type="button" class="bc-val3-btn-primary bcfx-btn-cta" data-bcfx-d3-open="1">Launch Celebration Vault +</button>
                            <button type="button" class="bc-val3-btn-ghost" data-bcfx-d3-switch="cards">Preview Dual Cards</button>
                        </div>
                    </div>

                    <!-- RIGHT COLUMN: Live Celebration Meter & Dual Glossy Cards -->
                    <div class="bc-val3-card bc-val3-card--right bcfx-gloss-card">
                        <div class="bc-val3-vault-head">
                            <div>
                                <span class="bc-val3-vault-label"><?php echo bc_festive_e($d3['vault_label']); ?></span>
                                <h2 class="bc-val3-vault-title"><?php echo bc_festive_e($d3['vault_title']); ?></h2>
                            </div>
                            <div class="bc-val3-tabs">
                                <button type="button" class="bc-val3-tab is-active" data-bcfx-d3-switch="pot">Live Vault</button>
                                <button type="button" class="bc-val3-tab" data-bcfx-d3-switch="cards">Virtual Cards</button>
                            </div>
                        </div>

                        <div class="bc-val3-meter-box">
                            <div class="bc-val3-meter-nums">
                                <div>
                                    <span>Pooled + Auto Bonus</span>
                                    <strong data-bcfx-d3-total="1">₦<?php echo number_format($init_total); ?></strong>
                                </div>
                                <div class="bc-val3-meter-right">
                                    <span>Goal Target</span>
                                    <strong data-bcfx-d3-goal-label="1">₦<?php echo number_format($goal); ?> (<?php echo $init_pct; ?>%)</strong>
                                </div>
                            </div>
                            <div class="bc-val3-bar-track">
                                <div class="bc-val3-bar-fill bcfx-bar-fill" data-bcfx-d3-bar="1" style="width:<?php echo $init_pct; ?>%"></div>
                            </div>
                            <div class="bc-val3-match-note">
                                <span data-bcfx-d3-match-label="1">+₦<?php echo number_format($init_match); ?> Celebration Match (+<?php echo (int)round($match_pct * 100); ?>%)</span>
                                <span>Instant Discounts Active</span>
                            </div>
                        </div>

                        <div class="bc-val3-panel" data-bcfx-d3-panel="pot">
                            <div class="bc-val3-partners">
                                <div class="bc-val3-partner">
                                    <div class="bc-val3-avatar">YOU</div>
                                    <div>
                                        <strong>Your Share</strong>
                                        <span data-bcfx-d3-host="1">₦50,000 (50%)</span>
                                    </div>
                                </div>
                                <div class="bc-val3-partner">
                                    <div class="bc-val3-avatar bcfx-avatar-accent"><?php echo bc_festive_e($d3['partner_icon']); ?></div>
                                    <div>
                                        <strong><?php echo bc_festive_e($d3['partner_label']); ?></strong>
                                        <span data-bcfx-d3-partner="1">₦50,000 (50%)</span>
                                    </div>
                                </div>
                            </div>

                            <div class="bc-val3-perks-grid">
                                <?php foreach ($d3['perks'] as $pk): ?>
                                    <div class="bc-val3-perk">
                                        <span><?php echo bc_festive_e($pk[0]); ?></span>
                                        <strong<?php echo !empty($pk[2]) ? ' data-bcfx-d3-perk-match="1"' : ''; ?>><?php echo bc_festive_e($pk[1]); ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="bc-val3-panel" data-bcfx-d3-panel="cards" hidden>
                            <div class="bc-val3-dual-cards">
                                <div class="bc-val3-vcard bcfx-vcard-1">
                                    <div class="bc-val3-vcard-top">
                                        <span><?php echo bc_festive_e($brand_upper . ' • ' . $d3['card1_title']); ?></span>
                                        <em>Card 1/2</em>
                                    </div>
                                    <div class="bc-val3-vcard-num">•••• &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; 1960</div>
                                    <div class="bc-val3-vcard-foot">
                                        <span>Host Share</span>
                                        <strong data-bcfx-d3-c1="1">50% Split Limit</strong>
                                    </div>
                                </div>
                                <div class="bc-val3-vcard bcfx-vcard-2">
                                    <div class="bc-val3-vcard-top">
                                        <span><?php echo bc_festive_e($d3['card2_title']); ?></span>
                                        <em>Card 2/2</em>
                                    </div>
                                    <div class="bc-val3-vcard-num">•••• &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; 2026</div>
                                    <div class="bc-val3-vcard-foot">
                                        <span>Partner Share</span>
                                        <strong data-bcfx-d3-c2="1">50% Split Limit</strong>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="bc-val3-sim-row">
                            <button type="button" class="bc-val3-sim-btn" data-bcfx-d3-topup="1">&#9889; Simulate +₦5,000 Top-Up</button>
                            <a href="/web/Dashboard.php" class="bc-val3-link">Open Wallet &rarr;</a>
                            <?php if ($mode !== 'preview'): ?>
                                <button type="button" class="bc-festive-close bc-val3-close" aria-label="Restore default hero" data-bc-festive-close="1">&times;</button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="bc-val2-modal" data-bcfx-d3-modal="1" hidden>
                    <div class="bc-val2-modal-backdrop" data-bcfx-d3-close="1"></div>
                    <div class="bc-val2-modal-card" role="dialog" aria-modal="true">
                        <button type="button" class="bc-val2-modal-x" data-bcfx-d3-close="1" aria-label="Close modal">&times;</button>
                        <span class="bc-val3-live-pill bcfx-live-pill"><i aria-hidden="true"></i> <?php echo bc_festive_e($d3['live_pill']); ?></span>
                        <h3><?php echo bc_festive_e($d3['modal_title']); ?></h3>
                        <p class="bc-val2-modal-sub">Lock in your <strong data-bcfx-d3-modal-total="1">₦<?php echo number_format($init_total); ?></strong> celebration vault &amp; unlock all festival discounts.</p>
                        <div class="bc-val2-modal-field">
                            <label>Vault Name</label>
                            <input type="text" value="<?php echo bc_festive_e($d3['modal_default_name']); ?>">
                        </div>
                        <div class="bc-val2-modal-field">
                            <label>Invite Partner Email or Handle</label>
                            <input type="text" placeholder="partner@email.com">
                        </div>
                        <div class="bc-val2-modal-actions">
                            <a href="/web/Dashboard.php" class="bc-val3-btn-primary bcfx-btn-cta">Launch Vault in Dashboard &rarr;</a>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif;

        return ob_get_clean();
    }
}
