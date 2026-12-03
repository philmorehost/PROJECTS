<?php
/**
 * Automated Worldwide Festive Celebrations Engine
 *
 * - Automated global festival calendar (fixed Gregorian, dynamic Computus/weekday,
 *   and multi-year Lunar/Lunisolar tables for 2024-2038).
 * - 3 unique, original cinematic live-action designs per festival:
 *     design_1: Aurora Silk Ribbon & Orbiting 3D Medallions
 *     design_2: Floating Celestial Lanterns & Kinetic Particle Stage
 *     design_3: Prism Spectrum Wave & Rolling Emblem Carousel
 * - Zero static bulb-wire flag garlands; GPU-friendly animations + reduced-motion support.
 * - Controllable via Service Control Center (`festive_celebrations`) and dedicated
 *   FestiveCelebrations.php pages in bc-admin (SAAS/NON-SAAS) and bc-spadmin.
 */

if (!function_exists('bc_festive_e')) {
    function bc_festive_e($val) {
        return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
    }
}

require_once __DIR__ . '/bc-festive-bespoke.php';

if (!function_exists('bc_festive_easter_ymd')) {
    /**
     * Anonymous Gregorian Easter algorithm (works without ext-calendar).
     */
    function bc_festive_easter_ymd($year) {
        $y = (int)$year;
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return sprintf('%04d-%02d-%02d', $y, $month, $day);
    }
}

if (!function_exists('bc_festive_thanksgiving_ymd')) {
    /**
     * 4th Thursday of November for any year.
     */
    function bc_festive_thanksgiving_ymd($year) {
        $y = (int)$year;
        $nov1 = mktime(12, 0, 0, 11, 1, $y);
        $w = (int)date('w', $nov1); // 0=Sun..4=Thu..6=Sat
        $offset = (4 - $w + 7) % 7;
        $day = 1 + $offset + 21;
        return sprintf('%04d-11-%02d', $y, $day);
    }
}

if (!function_exists('bc_festive_lunar_table')) {
    /**
     * Astronomical/civil calendar dates for major moveable festivals (2024-2038).
     */
    function bc_festive_lunar_table() {
        return array(
            'ramadan' => array(
                2024 => array('2024-03-11', '2024-04-08'),
                2025 => array('2025-03-01', '2025-03-29'),
                2026 => array('2026-02-18', '2026-03-19'),
                2027 => array('2027-02-08', '2027-03-08'),
                2028 => array('2028-01-28', '2028-02-25'),
                2029 => array('2029-01-16', '2029-02-13'),
                2030 => array('2030-01-05', '2030-02-03'),
                2031 => array('2031-12-15', '2032-01-13'),
                2032 => array('2032-12-04', '2033-01-01'),
                2033 => array('2033-11-23', '2033-12-21'),
                2034 => array('2034-11-12', '2034-12-11'),
                2035 => array('2035-11-01', '2035-11-30'),
                2036 => array('2036-10-21', '2036-11-18'),
                2037 => array('2037-10-10', '2037-11-08'),
                2038 => array('2038-09-29', '2038-10-28'),
            ),
            'eid_fitr' => array(
                2024 => '2024-04-10', 2025 => '2025-03-30', 2026 => '2026-03-20',
                2027 => '2027-03-09', 2028 => '2028-02-26', 2029 => '2029-02-14',
                2030 => '2030-02-04', 2031 => '2031-01-24', 2032 => '2032-01-14',
                2033 => '2033-01-02', 2034 => '2034-12-12', 2035 => '2035-12-01',
                2036 => '2036-11-19', 2037 => '2037-11-09', 2038 => '2038-10-29',
            ),
            'eid_adha' => array(
                2024 => '2024-06-16', 2025 => '2025-06-06', 2026 => '2026-05-27',
                2027 => '2027-05-16', 2028 => '2028-05-05', 2029 => '2029-04-24',
                2030 => '2030-04-13', 2031 => '2031-04-02', 2032 => '2032-03-22',
                2033 => '2033-03-11', 2034 => '2034-02-28', 2035 => '2035-02-18',
                2036 => '2036-02-07', 2037 => '2037-01-26', 2038 => '2038-01-16',
            ),
            'diwali' => array(
                2024 => '2024-11-01', 2025 => '2025-10-20', 2026 => '2026-11-08',
                2027 => '2027-10-29', 2028 => '2028-10-17', 2029 => '2029-11-05',
                2030 => '2030-10-26', 2031 => '2031-11-14', 2032 => '2032-11-02',
                2033 => '2033-10-22', 2034 => '2034-11-10', 2035 => '2035-10-30',
                2036 => '2036-10-19', 2037 => '2037-11-07', 2038 => '2038-10-27',
            ),
            'hanukkah' => array(
                2024 => array('2024-12-25', '2025-01-02'),
                2025 => array('2025-12-14', '2025-12-22'),
                2026 => array('2026-12-04', '2026-12-12'),
                2027 => array('2027-12-24', '2028-01-01'),
                2028 => array('2028-12-12', '2028-12-20'),
                2029 => array('2029-12-01', '2029-12-09'),
                2030 => array('2030-12-20', '2030-12-28'),
                2031 => array('2031-12-09', '2031-12-17'),
                2032 => array('2032-11-27', '2032-12-05'),
                2033 => array('2033-12-16', '2033-12-24'),
                2034 => array('2034-12-06', '2034-12-14'),
                2035 => array('2035-12-25', '2036-01-02'),
                2036 => array('2036-12-13', '2036-12-21'),
                2037 => array('2037-12-02', '2037-12-10'),
                2038 => array('2038-12-21', '2038-12-29'),
            ),
        );
    }
}

if (!function_exists('bc_festive_catalog')) {
    /**
     * All major global festive celebrations with 3 distinct cinematic design options each.
     */
    function bc_festive_catalog() {
        return array(
            'christmas' => array(
                'slug' => 'christmas',
                'name' => 'Christmas Celebration',
                'region' => 'Worldwide',
                'tagline' => 'Joy, Peace & Festive Wonder',
                'headline' => 'Merry Christmas & Season’s Greetings',
                'subline' => 'Celebrating warmth, generosity & seamless festive moments worldwide',
                'schedule_note' => 'Auto-activates in the last week of November (Nov 24 – Dec 26)',
                'priority' => 95,
                'particle' => 'snowfall',
                'palette' => array('#0B2622', '#4E34C9', '#F3D08A'),
                'motifs' => array('snowflake', 'star', 'gift', 'bell'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Nordic Solstice — Draped Bulbs, Floating Santa & Snowfall',
                        'effect' => 'Draped Rope & Teardrop Bulbs · Floating Santa & Glowing Gift Sack · Snowfall',
                        'summary' => 'Scalloped twine & rope garland with warm glowing teardrop bulbs, floating Santa carrying a pulsing radiant gift sack, and falling snow.',
                    ),
                    'design_2' => array(
                        'name' => 'Cinematic Christmas — 3-Sided Flag Garlands, Santa Baubles & Illuminated Tree',
                        'effect' => '3-Sided Flag String Lights · Hanging Santa Baubles · Illuminated Tree · Bokeh Snow',
                        'summary' => 'Top, left & right scalloped flag-bulb garlands, suspended crimson & gold Father Christmas baubles, glowing 4-tier Christmas tree, and 3-layer bokeh snow.',
                    ),
                    'design_3' => array(
                        'name' => 'Cinematic Holiday — 18-Flag Catenary Garland, Spark Mascot & Bokeh Snow',
                        'effect' => '18-Flag Catenary String Lights · Santa-Hat Star Mascot · Depth Bokeh Snow',
                        'summary' => 'Royal indigo ambient blooms, 18 glowing circular country-flag bulbs on a 6-swag silver wire, animated Spark star mascot in a Santa hat, and depth-of-field snow.',
                    ),
                ),
            ),
            'new_year' => array(
                'slug' => 'new_year',
                'name' => 'New Year Celebration',
                'region' => 'Worldwide',
                'tagline' => 'New Horizons & Brilliant Beginnings',
                'headline' => 'Happy New Year Worldwide',
                'subline' => 'Stepping into a luminous year of global speed & opportunity',
                'schedule_note' => 'Auto-activates Jan 1 (00:00:01) – Jan 7',
                'priority' => 92,
                'particle' => 'fireworks',
                'palette' => array('#120954', '#5338D4', '#FFD875'),
                'motifs' => array('sparkburst', 'compass', 'crown', 'diamond'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Walking Into the New Year — Horizon Highway, Ribbon & Fireworks',
                        'effect' => 'Horizon Highway & Walker · Automated Outgoing ↔ Incoming Year Loop · 18-Flag Garland · Fireworks',
                        'summary' => 'Perspective golden horizon highway with walking silhouette, sweeping golden ribbon, automated outgoing-to-incoming year loop, party-hat Spark mascot, 18 country flag lights, and fireworks.',
                    ),
                    'design_2' => array(
                        'name' => 'Egg Hatch Evolution — Outgoing Shell Shatters Into Incoming Year',
                        'effect' => '3-Phase Egg Hatch Loop · Golden Crack Fissures · Shattered Shards · Crowned Spark & Fireworks',
                        'summary' => 'Violet-gold porcelain egg embossed with the outgoing year wobbles, cracks with glowing fissures, and shatters to reveal the liquid-gold incoming year amidst fireworks and 18 country flag lights.',
                    ),
                    'design_3' => array(
                        'name' => 'Cinematic New Year — Monumental Watermark, Spark & Fireworks Finale',
                        'effect' => 'Shimmering Year Watermark · 18-Flag Catenary Lights · Party-Hat Spark · Chrysanthemum Fireworks',
                        'summary' => 'Royal indigo atmosphere with shimmering automated year watermark, 18 glowing country flag ornaments, party-hat Spark mascot, champagne bokeh, and continuous physics fireworks.',
                    ),
                ),
            ),
            'valentine' => array(
                'slug' => 'valentine',
                'name' => 'Valentine’s Season',
                'region' => 'Worldwide',
                'tagline' => 'Love, Connection & Thoughtful Gifting',
                'headline' => 'Happy Valentine’s Day',
                'subline' => 'Sending warmth, care & instant global gifts to the people who matter',
                'schedule_note' => 'Auto-activates Feb 7 – Feb 16',
                'priority' => 80,
                'particle' => 'petals',
                'palette' => array('#0B0518', '#EC4899', '#F43F5E'),
                'motifs' => array('heart', 'sparkle', 'ribbon', 'rose'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Cinematic Romance — Heart Garland, Foil Balloons & Click-Anywhere Love Sparkles',
                        'effect' => 'Draped Heart Garland · Swinging Foil Balloons · Click Any Button or Anywhere for Love Sparkles',
                        'summary' => 'Romantic top fairy-light & dangling heart garland, swinging ruby & rose-gold foil heart balloons, rising petals, and interactive click-anywhere love sparkles.',
                    ),
                    'design_2' => array(
                        'name' => 'Valentine Love Gift Hamper & Service Discounts (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Curated Love Gift Pack · 30% Off Service Bundles · Luxury 3D Hamper',
                        'summary' => 'Takes over the website hero section with a side-by-side interactive Love Gift Pack bundle selector, up to 30% service discounts, and 3D velvet gift hamper.',
                    ),
                    'design_3' => array(
                        'name' => 'Live Split Vault & Couple Pot + Love Gift Pack (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Shared Couple Pot · Global Transfer 50% Off Gift Pack · Dual Virtual Cards',
                        'summary' => 'Takes over the website hero section with an interactive couple split pot, Naira presets & slider, included Valentine Love Gift Pack with 50% off Global Transfers, and dual cards.',
                    ),
                ),
            ),
            'ramadan' => array(
                'slug' => 'ramadan',
                'name' => 'Ramadan Mubarak',
                'region' => 'Middle East · Africa · Asia · Global',
                'tagline' => 'Grace, Reflection & Generosity',
                'headline' => 'Ramadan Kareem & Mubarak',
                'subline' => 'May this blessed month bring peace, light & boundless kindness',
                'schedule_note' => 'Auto-activates 5 days before Ramadan through the holy month',
                'priority' => 84,
                'particle' => 'stardust',
                'palette' => array('#047857', '#1E3A8A', '#FBBF24'),
                'motifs' => array('crescent', 'fanous', 'octagram', 'star'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Moonlit Crescent Garland & Interactive HUD',
                        'effect' => 'Crescent Garland · Floating 3D Hilal Crests · Starlight HUD',
                        'summary' => 'Emerald-and-gold draped crescent garland, floating 3D moon medallions, and an interactive starlight glow controller.',
                    ),
                    'design_2' => array(
                        'name' => 'Brass Fanous & Ramadan Blessing Packs (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Islamic Arch & Fanous · Zero-Fee Zakat Packs',
                        'summary' => 'Glossy 3D Hero Section takeover featuring a moonlit arch, brass fanous lanterns, and interactive Suhoor, Iftar & Zakat packs.',
                    ),
                    'design_3' => array(
                        'name' => 'Iftar & Sadaqah Blessing Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Live Sadaqah Vault · Dual Virtual Passes',
                        'summary' => 'Glossy 3D Hero Section takeover with an interactive Ramadan Sadaqah pool slider, +5% bonus meter, and dual blessing passes.',
                    ),
                ),
            ),
            'eid_fitr' => array(
                'slug' => 'eid_fitr',
                'name' => 'Eid al-Fitr Celebration',
                'region' => 'Middle East · Africa · Asia · Global',
                'tagline' => 'Gratitude, Joy & Shared Blessings',
                'headline' => 'Eid Mubarak · Happy Eid al-Fitr',
                'subline' => 'Celebrating togetherness, gratitude & joyful moments across borders',
                'schedule_note' => 'Auto-activates 3 days before Eid al-Fitr through +4 days',
                'priority' => 91,
                'particle' => 'goldconfetti',
                'palette' => array('#0D9488', '#F59E0B', '#A855F7'),
                'motifs' => array('crescent', 'octagram', 'fanous', 'sparkburst'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Royal Hilal Garland & Octagram Seals',
                        'effect' => 'Teal-Gold Garland · 3D Octagram Crests · Eid Confetti HUD',
                        'summary' => 'Jewel-toned octagonal star garland, 3D crescent emblems, and an interactive golden Eid celebration HUD.',
                    ),
                    'design_2' => array(
                        'name' => 'Eidiya Gift Stack & Hilal Crown (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Eidiya Boxes · Up to 30% Off Gift Packs',
                        'summary' => 'Glossy 3D Hero Section takeover showcasing stacked turquoise, amethyst & gold Eidiya gift boxes with interactive tier deals.',
                    ),
                    'design_3' => array(
                        'name' => 'Live Eidiya Split Vault & Feast Pot (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Live Eidiya Pot · 50% Off Global Eidiya FX',
                        'summary' => 'Glossy 3D Hero Section takeover with a live sibling & family Eidiya split meter, +6% bonus match, and dual festive cards.',
                    ),
                ),
            ),
            'easter' => array(
                'slug' => 'easter',
                'name' => 'Easter & Spring Renewal',
                'region' => 'Europe · Americas · Africa · Global',
                'tagline' => 'Hope, Renewal & Bright Horizons',
                'headline' => 'Happy Easter Celebration',
                'subline' => 'Wishing renewed joy, vibrant energy & bright beginnings',
                'schedule_note' => 'Auto-activates Holy Week (7 days before Easter Sunday through +3 days)',
                'priority' => 88,
                'particle' => 'petals',
                'palette' => array('#8B5CF6', '#10B981', '#FBBF24'),
                'motifs' => array('blossom', 'sunburst', 'butterfly', 'diamond'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Spring Blossom Garland & Crystal Egg Crests',
                        'effect' => 'Spring Floral Garland · 3D Egg Seals · Petal Gust HUD',
                        'summary' => 'Pastel floral garland, iridescent 3D spring egg crests, and an interactive petal-gust celebration controller.',
                    ),
                    'design_2' => array(
                        'name' => 'Iridescent Easter Basket & Spring Deals (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Spring Basket & Eggs · 25% Off Bundles',
                        'summary' => 'Glossy 3D Hero Section takeover with a golden woven spring basket, patterned Easter eggs, and interactive holiday gift packs.',
                    ),
                    'design_3' => array(
                        'name' => 'Spring Renewal Getaway Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Live Spring Pot · Dual Holiday Cards',
                        'summary' => 'Glossy 3D Hero Section takeover featuring a crystal Easter egg crest, live holiday goal slider, and dual spring cards.',
                    ),
                ),
            ),
            'africa_day' => array(
                'slug' => 'africa_day',
                'name' => 'Africa Day Celebration',
                'region' => 'Africa & Global Diaspora',
                'tagline' => 'Unity, Innovation & Continental Pride',
                'headline' => 'Happy Africa Day',
                'subline' => 'Celebrating African creativity, unity & borderless digital progress',
                'schedule_note' => 'Auto-activates May 18 – May 28',
                'priority' => 85,
                'particle' => 'goldconfetti',
                'palette' => array('#059669', '#F59E0B', '#DC2626'),
                'motifs' => array('sunburst', 'crown', 'diamond', 'star'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Pan-African Sun Garland & Heritage Crests',
                        'effect' => 'Kente-Palette Garland · 3D Continent Crests · Unity Burst HUD',
                        'summary' => 'Emerald, gold & crimson sun garland, floating 3D golden continent medallions, and interactive unity sparks.',
                    ),
                    'design_2' => array(
                        'name' => 'Golden Continent & Creator Heritage Packs (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Africa Globe & Kente Gifts · 30% Off',
                        'summary' => 'Glossy 3D Hero Section takeover showcasing a golden Africa globe with orbital rings and interactive diaspora & creator packs.',
                    ),
                    'design_3' => array(
                        'name' => 'Ubuntu Borderless Venture Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Cross-Border FX -50% · Dual Founder Cards',
                        'summary' => 'Glossy 3D Hero Section takeover with a live Pan-African venture pool, +6% match bonus, and dual global founder cards.',
                    ),
                ),
            ),
            'eid_adha' => array(
                'slug' => 'eid_adha',
                'name' => 'Eid al-Adha Celebration',
                'region' => 'Middle East · Africa · Asia · Global',
                'tagline' => 'Devotion, Sacrifice & Community',
                'headline' => 'Eid al-Adha Mubarak',
                'subline' => 'Wishing peace, abundance & joyful celebrations with loved ones',
                'schedule_note' => 'Auto-activates 6 days before Eid al-Adha through +4 days',
                'priority' => 90,
                'particle' => 'stardust',
                'palette' => array('#1D4ED8', '#D97706', '#10B981'),
                'motifs' => array('crescent', 'fanous', 'octagram', 'star'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Sapphire Sanctuary Garland & Astrolabe Crests',
                        'effect' => 'Sapphire-Gold Garland · 3D Crescent Seals · Blessing Spark HUD',
                        'summary' => 'Sapphire and burnished-gold crescent garland with floating 3D astrolabe emblems and ambient glow controls.',
                    ),
                    'design_2' => array(
                        'name' => 'Sanctuary Dome & Qurbani Gift Coffers (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Dome Arch & Coffers · 0% Sharing Fee',
                        'summary' => 'Glossy 3D Hero Section takeover with a sapphire-gold sanctuary arch, wrapped sharing coffers, and fee-free Qurbani packs.',
                    ),
                    'design_3' => array(
                        'name' => 'Community Qurbani & Feast Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Pooled Sharing Vault · 50% Off Global FX',
                        'summary' => 'Glossy 3D Hero Section takeover enabling pooled family Qurbani contributions with +5% match and dual sharing passes.',
                    ),
                ),
            ),
            'independence_midyear' => array(
                'slug' => 'independence_midyear',
                'name' => 'Mid-Year Global Independence',
                'region' => 'North America · Africa · Global',
                'tagline' => 'Liberty, Unity & Summer Fireworks',
                'headline' => 'Happy Independence & Mid-Year Celebration',
                'subline' => 'Celebrating freedom, community & borderless summer moments',
                'schedule_note' => 'Auto-activates Jun 28 – Jul 7',
                'priority' => 83,
                'particle' => 'fireworks',
                'palette' => array('#2563EB', '#EF4444', '#F8FAFC'),
                'motifs' => array('sparkburst', 'star', 'compass', 'ribbon'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Starlight Liberty Garland & Prism Star Seals',
                        'effect' => 'Cobalt-Crimson Garland · 3D Star Shields · Firework HUD',
                        'summary' => 'Draped cobalt, crimson & silver star garland with 3D metallic star crests and interactive firework bursts.',
                    ),
                    'design_2' => array(
                        'name' => 'Liberty Shield & Summer Travel Packs (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Star Shield & Fireworks · 30% Off',
                        'summary' => 'Glossy 3D Hero Section takeover starring a cobalt-crimson Liberty shield, fireworks, and travel & gift card bundles.',
                    ),
                    'design_3' => array(
                        'name' => 'Summer Trip & Fireworks Pool Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Live Travel Vault · Dual Global Cards',
                        'summary' => 'Glossy 3D Hero Section takeover with a live summer trip pool, +5% bonus meter, and dual Starlight virtual cards.',
                    ),
                ),
            ),
            'nigeria_independence' => array(
                'slug' => 'nigeria_independence',
                'name' => 'Nigeria Independence Day',
                'region' => 'Nigeria & Global Diaspora',
                'tagline' => 'Green, White & Bold Progress',
                'headline' => 'Happy Nigeria Independence Day',
                'subline' => 'Celebrating resilience, innovation & unstoppable Nigerian brilliance',
                'schedule_note' => 'Auto-activates Sep 24 – Oct 5 (Peak: Oct 1)',
                'priority' => 89,
                'particle' => 'goldconfetti',
                'palette' => array('#008751', '#10B981', '#FBBF24'),
                'motifs' => array('star', 'crown', 'sunburst', 'ribbon'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Green-White-Green Garland & 3D Unity Shield',
                        'effect' => 'Nigerian Flag Garland · 3D Unity Shields · Naija Confetti HUD',
                        'summary' => 'Draped Green-White-Green flag charm garland, 3D Nigerian emerald unity shields, and interactive Oct 1 confetti.',
                    ),
                    'design_2' => array(
                        'name' => '3D Waving Nigeria Flag & Gift Hampers (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Glossy Dark/White/Green 3D · Flag & Gifts',
                        'summary' => 'Glossy dark/white/green 3D Hero Section takeover featuring a waving Nigerian flag, wrapped Independence gifts & Oct 1 hampers.',
                    ),
                    'design_3' => array(
                        'name' => 'Naija Unity Vault & Oct 1 Freedom Cards (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Glossy Emerald 3D Vault · +8% Bonus Match',
                        'summary' => 'Glossy dark/white/green 3D Hero Section takeover with an Oct 1 Unity Vault, +8% match, and dual Green-White virtual cards.',
                    ),
                ),
            ),
            'diwali' => array(
                'slug' => 'diwali',
                'name' => 'Diwali — Festival of Lights',
                'region' => 'India · South Asia · Global',
                'tagline' => 'Light Over Darkness & Radiant Joy',
                'headline' => 'Happy Diwali · Shubh Deepavali',
                'subline' => 'Illuminating every transaction with warmth, light & prosperity',
                'schedule_note' => 'Auto-activates 7 days before Diwali through +4 days',
                'priority' => 87,
                'particle' => 'embers',
                'palette' => array('#F59E0B', '#DB2777', '#7C3AED'),
                'motifs' => array('diya', 'lotus', 'sparkburst', 'star'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Glowing Diya Garland & Lotus Mandala Seals',
                        'effect' => 'Saffron-Magenta Garland · 3D Diya Crests · Sparkler HUD',
                        'summary' => 'Radiant diya flame garland, floating 3D lotus-diya medallions, and an interactive golden Diwali sparkler HUD.',
                    ),
                    'design_2' => array(
                        'name' => 'Brass Diyas, Rangoli & Shagun Boxes (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Diya & Rangoli · 30% Off Shagun',
                        'summary' => 'Glossy 3D Hero Section takeover featuring brass diya lamps over a lotus rangoli mandala with interactive Shagun gift hampers.',
                    ),
                    'design_3' => array(
                        'name' => 'Lakshmi Prosperity Shagun Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Live Shagun Pot · 50% Off Global FX',
                        'summary' => 'Glossy 3D Hero Section takeover with an interactive Diwali prosperity pool, +6% match bonus, and dual gold passes.',
                    ),
                ),
            ),
            'thanksgiving' => array(
                'slug' => 'thanksgiving',
                'name' => 'Global Harvest & Thanksgiving',
                'region' => 'Americas · Global Harvest Season',
                'tagline' => 'Gratitude, Abundance & Warmth',
                'headline' => 'Happy Harvest & Thanksgiving',
                'subline' => 'Grateful for our community, partners & global milestones together',
                'schedule_note' => 'Auto-activates mid-November leading up to Christmas season',
                'priority' => 78,
                'particle' => 'embers',
                'palette' => array('#D97706', '#EA580C', '#FBBF24'),
                'motifs' => array('sunburst', 'diamond', 'blossom', 'star'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Autumn Maple Garland & Copper Harvest Seals',
                        'effect' => 'Amber-Copper Garland · 3D Harvest Crests · Maple Ember HUD',
                        'summary' => 'Burnished autumn maple leaf garland, 3D harvest crests, and an interactive warm fireside glow controller.',
                    ),
                    'design_2' => array(
                        'name' => 'Golden Cornucopia & Gratitude Hampers (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D Cornucopia & Crates · 25% Off Feast',
                        'summary' => 'Glossy 3D Hero Section takeover featuring a golden autumn cornucopia, wrapped gratitude crates & family feast deals.',
                    ),
                    'design_3' => array(
                        'name' => 'Harvest Abundance & Feast Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Live Feast Vault · Dual Gratitude Passes',
                        'summary' => 'Glossy 3D Hero Section takeover with a pooled Thanksgiving feast goal slider, +5% bonus match, and dual cards.',
                    ),
                ),
            ),
            'hanukkah' => array(
                'slug' => 'hanukkah',
                'name' => 'Hanukkah — Festival of Lights',
                'region' => 'Worldwide',
                'tagline' => 'Eight Nights of Radiant Light',
                'headline' => 'Chag Sameach · Happy Hanukkah',
                'subline' => 'Sharing warmth, light & joyful celebration across eight bright nights',
                'schedule_note' => 'Auto-activates Kislev 25 window (when outside primary Christmas priority)',
                'priority' => 75,
                'particle' => 'stardust',
                'palette' => array('#1D4ED8', '#38BDF8', '#FBBF24'),
                'motifs' => array('star', 'diamond', 'sparkburst', 'compass'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Sapphire Star Garland & Candlelight Seals',
                        'effect' => 'Cobalt-Frost Garland · 3D Star Seals · Candlelight HUD',
                        'summary' => 'Sapphire and silver Star of David garland with 3D frosted crystal crests and interactive candlelight glow.',
                    ),
                    'design_2' => array(
                        'name' => 'Golden Menorah & Eight-Night Gelt Packs (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · 3D 9-Branch Menorah · 25% Off Gelt',
                        'summary' => 'Glossy 3D Hero Section takeover with a glowing 9-branch golden Menorah, cobalt gift boxes & eight-night gelt bundles.',
                    ),
                    'design_3' => array(
                        'name' => 'Eight Nights Gelt & Lights Vault (Hero Takeover)',
                        'effect' => 'Hero Section Takeover · Live Gelt Pot · 50% Off Global FX',
                        'summary' => 'Glossy 3D Hero Section takeover with a live eight-night gelt pool, +5% bonus meter, and dual Festival of Lights cards.',
                    ),
                ),
            ),
        );
    }
}

if (!function_exists('bc_festive_window_for_year')) {
    /**
     * Compute [start_ts, end_ts, peak_ts] (midnight-to-23:59:59 UTC/server time) for a festival in $year.
     */
    function bc_festive_window_for_year($slug, $year) {
        $y = (int)$year;
        $lunar = bc_festive_lunar_table();
        $day = 86400;

        $mk = function ($ymd) {
            $ts = strtotime($ymd . ' 00:00:00');
            return $ts ?: 0;
        };

        switch ($slug) {
            case 'christmas':
                // Last week of November (Nov 24) through Boxing Day (Dec 26)
                return array($mk("$y-11-24"), $mk("$y-12-26") + $day - 1, $mk("$y-12-25"));

            case 'new_year':
                // Starts immediately at 00:00:01 of Jan 1 through Jan 7 23:59:59
                $start = strtotime("$y-01-01 00:00:01");
                return array($start ?: ($mk("$y-01-01") + 1), $mk("$y-01-07") + $day - 1, $mk("$y-01-01"));

            case 'valentine':
                return array($mk("$y-02-07"), $mk("$y-02-16") + $day - 1, $mk("$y-02-14"));

            case 'africa_day':
                return array($mk("$y-05-18"), $mk("$y-05-28") + $day - 1, $mk("$y-05-25"));

            case 'independence_midyear':
                return array($mk("$y-06-28"), $mk("$y-07-07") + $day - 1, $mk("$y-07-04"));

            case 'nigeria_independence':
                return array($mk("$y-09-24"), $mk("$y-10-05") + $day - 1, $mk("$y-10-01"));

            case 'easter':
                $peak = $mk(bc_festive_easter_ymd($y));
                return array($peak - 7 * $day, $peak + 4 * $day - 1, $peak);

            case 'thanksgiving':
                $peak = $mk(bc_festive_thanksgiving_ymd($y));
                $start = $peak - 9 * $day;
                // Hand off cleanly before Christmas starts on Nov 24
                $cap = $mk("$y-11-23") + $day - 1;
                $end = min($peak + 3 * $day - 1, $cap);
                if ($start > $cap) {
                    $start = $mk("$y-11-15");
                }
                return array($start, $end, min($peak, $cap));

            case 'ramadan':
                if (isset($lunar['ramadan'][$y])) {
                    $s = $mk($lunar['ramadan'][$y][0]);
                    $e = $mk($lunar['ramadan'][$y][1]);
                    return array($s - 5 * $day, $e + $day - 1, $s);
                }
                return null;

            case 'eid_fitr':
                if (isset($lunar['eid_fitr'][$y])) {
                    $peak = $mk($lunar['eid_fitr'][$y]);
                    return array($peak - 3 * $day, $peak + 5 * $day - 1, $peak);
                }
                return null;

            case 'eid_adha':
                if (isset($lunar['eid_adha'][$y])) {
                    $peak = $mk($lunar['eid_adha'][$y]);
                    return array($peak - 6 * $day, $peak + 5 * $day - 1, $peak);
                }
                return null;

            case 'diwali':
                if (isset($lunar['diwali'][$y])) {
                    $peak = $mk($lunar['diwali'][$y]);
                    return array($peak - 7 * $day, $peak + 5 * $day - 1, $peak);
                }
                return null;

            case 'hanukkah':
                if (isset($lunar['hanukkah'][$y])) {
                    $s = $mk($lunar['hanukkah'][$y][0]);
                    $e = $mk($lunar['hanukkah'][$y][1]);
                    return array($s - 3 * $day, $e + $day - 1, $s);
                }
                return null;
        }
        return null;
    }
}

if (!function_exists('bc_festive_resolve_active')) {
    /**
     * Returns the automatically active festival entry for $timestamp (or null if none active).
     * When $vendor_id !== null, skips festivals toggled OFF for that vendor/platform.
     * Includes 'window_start', 'window_end', 'peak_ts', 'window_label'.
     */
    function bc_festive_resolve_active($timestamp = null, $vendor_id = null) {
        $ts = ($timestamp !== null) ? (int)$timestamp : time();
        $year = (int)date('Y', $ts);
        $catalog = bc_festive_catalog();
        $matches = array();

        foreach ($catalog as $slug => $fest) {
            if ($vendor_id !== null && !bc_festive_is_enabled_for($slug, (int)$vendor_id)) {
                continue;
            }
            foreach (array($year - 1, $year, $year + 1) as $check_y) {
                $win = bc_festive_window_for_year($slug, $check_y);
                if (!$win) continue;
                list($start_ts, $end_ts, $peak_ts) = $win;
                if ($ts >= $start_ts && $ts <= $end_ts) {
                    $fest_copy = $fest;
                    $fest_copy['window_start'] = $start_ts;
                    $fest_copy['window_end'] = $end_ts;
                    $fest_copy['peak_ts'] = $peak_ts;
                    $fest_copy['window_label'] = date('M j', $start_ts) . ' – ' . date('M j, Y', $end_ts);
                    $fest_copy['peak_dist'] = abs($ts - $peak_ts);
                    $fest_copy['effective_priority'] = $fest['priority'] + ($fest_copy['peak_dist'] <= 86400 ? 10 : 0);
                    $matches[] = $fest_copy;
                    break;
                }
            }
        }

        if (empty($matches)) {
            return null;
        }

        usort($matches, function ($a, $b) {
            if ($a['effective_priority'] !== $b['effective_priority']) {
                return ($b['effective_priority'] <=> $a['effective_priority']);
            }
            if ($a['priority'] !== $b['priority']) {
                return ($b['priority'] <=> $a['priority']);
            }
            return ($a['peak_dist'] <=> $b['peak_dist']);
        });

        return $matches[0];
    }
}

if (!function_exists('bc_festive_next_upcoming')) {
    /**
     * Returns the next upcoming festival window relative to $timestamp.
     * When $vendor_id !== null, skips festivals toggled OFF for that vendor/platform.
     */
    function bc_festive_next_upcoming($timestamp = null, $vendor_id = null) {
        $ts = ($timestamp !== null) ? (int)$timestamp : time();
        $year = (int)date('Y', $ts);
        $catalog = bc_festive_catalog();
        $best = null;

        foreach ($catalog as $slug => $fest) {
            if ($vendor_id !== null && !bc_festive_is_enabled_for($slug, (int)$vendor_id)) {
                continue;
            }
            foreach (array($year, $year + 1) as $check_y) {
                $win = bc_festive_window_for_year($slug, $check_y);
                if (!$win) continue;
                list($start_ts, $end_ts, $peak_ts) = $win;
                if ($start_ts > $ts) {
                    if ($best === null || $start_ts < $best['window_start']) {
                        $best = $fest;
                        $best['window_start'] = $start_ts;
                        $best['window_end'] = $end_ts;
                        $best['peak_ts'] = $peak_ts;
                        $best['window_label'] = date('M j', $start_ts) . ' – ' . date('M j, Y', $end_ts);
                    }
                    break;
                }
            }
        }
        return $best;
    }
}

if (!function_exists('bc_festive_current_year_window')) {
    /**
     * Returns displayable window dates for a given festival in $year.
     */
    function bc_festive_current_year_window($slug, $year = null) {
        $y = ($year !== null) ? (int)$year : (int)date('Y');
        $win = bc_festive_window_for_year($slug, $y);
        if (!$win) return null;
        return array(
            'start_ts' => $win[0],
            'end_ts' => $win[1],
            'peak_ts' => $win[2],
            'label' => date('M j', $win[0]) . ' – ' . date('M j, Y', $win[1]),
        );
    }
}

if (!function_exists('bc_festive_decode_map')) {
    function bc_festive_decode_map($raw) {
        if (!is_string($raw) || trim($raw) === '') return array();
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return array();
        $out = array();
        foreach ($decoded as $k => $v) {
            if (is_string($k) && in_array($v, array('design_1', 'design_2', 'design_3', 'default'), true)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}

if (!function_exists('bc_festive_super_map')) {
    function bc_festive_super_map() {
        if (function_exists('getSuperAdminOption')) {
            return bc_festive_decode_map((string)getSuperAdminOption('festive_designs_json', ''));
        }
        return array();
    }
}

if (!function_exists('bc_festive_vendor_map')) {
    function bc_festive_vendor_map($vendor_id) {
        $vid = (int)$vendor_id;
        if ($vid > 0 && function_exists('getVendorOption')) {
            return bc_festive_decode_map((string)getVendorOption($vid, 'festive_designs_json', ''));
        }
        return array();
    }
}

if (!function_exists('bc_festive_decode_enabled_map')) {
    function bc_festive_decode_enabled_map($raw) {
        if (!is_string($raw) || trim($raw) === '') return array();
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return array();
        $out = array();
        foreach ($decoded as $k => $v) {
            if (!is_string($k) || $k === '') continue;
            if ($v === false || $v === 0 || $v === '0' || $v === 'off') {
                $out[$k] = false;
            } elseif ($v === true || $v === 1 || $v === '1' || $v === 'on') {
                $out[$k] = true;
            }
        }
        return $out;
    }
}

if (!function_exists('bc_festive_super_enabled_map')) {
    function bc_festive_super_enabled_map() {
        if (function_exists('getSuperAdminOption')) {
            return bc_festive_decode_enabled_map((string)getSuperAdminOption('festive_enabled_json', ''));
        }
        return array();
    }
}

if (!function_exists('bc_festive_vendor_enabled_map')) {
    function bc_festive_vendor_enabled_map($vendor_id) {
        $vid = (int)$vendor_id;
        if ($vid > 0 && function_exists('getVendorOption')) {
            return bc_festive_decode_enabled_map((string)getVendorOption($vid, 'festive_enabled_json', ''));
        }
        return array();
    }
}

if (!function_exists('bc_festive_is_enabled_for')) {
    /**
     * Resolve whether a specific festival is toggled ON for $vendor_id:
     *   Vendor explicit setting (true|false) -> Super Admin platform setting -> true (enabled by default).
     */
    function bc_festive_is_enabled_for($slug, $vendor_id = 0) {
        $vmap = bc_festive_vendor_enabled_map($vendor_id);
        if (array_key_exists($slug, $vmap)) {
            return (bool)$vmap[$slug];
        }
        $smap = bc_festive_super_enabled_map();
        if (array_key_exists($slug, $smap)) {
            return (bool)$smap[$slug];
        }
        return true;
    }
}

if (!function_exists('bc_festive_selected_design')) {
    /**
     * Resolve effective design for a festival:
     *   Vendor selection (design_1|design_2|design_3)
     *   -> Super Admin platform selection
     *   -> design_1 fallback.
     */
    function bc_festive_selected_design($slug, $vendor_id = 0) {
        $vmap = bc_festive_vendor_map($vendor_id);
        $vchoice = $vmap[$slug] ?? 'default';
        if (in_array($vchoice, array('design_1', 'design_2', 'design_3'), true)) {
            return $vchoice;
        }
        $smap = bc_festive_super_map();
        $schoice = $smap[$slug] ?? 'design_1';
        if (in_array($schoice, array('design_1', 'design_2', 'design_3'), true)) {
            return $schoice;
        }
        return 'design_1';
    }
}

if (!function_exists('bc_festive_motif_svg')) {
    /**
     * Crisp inline vector motifs (non-flag, custom seasonal geometry).
     */
    function bc_festive_motif_svg($motif) {
        switch ($motif) {
            case 'snowflake':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2v20M2 12h20M4.93 4.93l14.14 14.14M19.07 4.93L4.93 19.07"/><path d="M9.5 4.5L12 7l2.5-2.5M9.5 19.5L12 17l2.5 2.5M4.5 9.5L7 12l-2.5 2.5M19.5 9.5L17 12l2.5 2.5"/></svg>';
            case 'gift':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13M5 12v7a2 2 0 002 2h10a2 2 0 002-2v-7"/><path d="M12 8c-1.8 0-4.5-1-4.5-3.2A2.3 2.3 0 0112 4.5 2.3 2.3 0 0116.5 4.8C16.5 7 13.8 8 12 8z"/></svg>';
            case 'bell':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9a6 6 0 0112 0c0 6 2 8 2 8H4s2-2 2-8"/><path d="M10 20a2 2 0 004 0"/></svg>';
            case 'crescent':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.5 15.5A7.5 7.5 0 019.5 4.5a7.5 7.5 0 1010 10 7.4 7.4 0 01-2 1z"/><path d="M16 5l.8 1.6 1.7.2-1.2 1.2.3 1.7L16 8.9l-1.6.8.3-1.7-1.2-1.2 1.7-.2z"/></svg>';
            case 'fanous':
            case 'lantern':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2v2M8 7l4-3 4 3"/><path d="M7 7h10l1.5 6.5L15 19H9l-3.5-5.5L7 7z"/><path d="M12 7v12M9 21h6"/></svg>';
            case 'octagram':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="5" width="14" height="14" rx="1.5"/><rect x="5" y="5" width="14" height="14" rx="1.5" transform="rotate(45 12 12)"/><circle cx="12" cy="12" r="2.2"/></svg>';
            case 'diya':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3c1.8 2.2 2.5 3.8 2.5 5.2a2.5 2.5 0 01-5 0C9.5 6.8 10.2 5.2 12 3z"/><path d="M4 13h16c-.8 4.2-4 6.5-8 6.5S4.8 17.2 4 13z"/><path d="M8 21h8"/></svg>';
            case 'lotus':
            case 'blossom':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4c2.4 3 3.2 6.2 0 9.5C8.8 10.2 9.6 7 12 4z"/><path d="M12 13.5c3.2-3 6.5-3 8.5-.5-2 3.8-5.2 5.2-8.5 4.2"/><path d="M12 13.5c-3.2-3-6.5-3-8.5-.5 2 3.8 5.2 5.2 8.5 4.2"/><path d="M5 19h14"/></svg>';
            case 'heart':
            case 'rose':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20.5s-7.5-4.7-9.2-9.1C1.6 8.3 3.6 5 6.9 5c1.9 0 3.6 1 5.1 2.7C13.5 6 15.2 5 17.1 5c3.3 0 5.3 3.3 4.1 6.4-1.7 4.4-9.2 9.1-9.2 9.1z"/></svg>';
            case 'coin':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><rect x="9.5" y="9.5" width="5" height="5" rx=".5"/></svg>';
            case 'knot':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l4 4-4 4-4-4 4-4zM5 10l4 4-4 4M19 10l-4 4 4 4M12 13l4 4-4 4-4-4 4-4z"/></svg>';
            case 'crown':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 18h18l-1.5-10-4.5 4-3-6-3 6-4.5-4L3 18z"/></svg>';
            case 'sunburst':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M19.1 4.9L17 7M7 17l-2.1 2.1"/></svg>';
            case 'butterfly':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 6v13"/><path d="M12 10C9 5 3.5 5 3.5 9.5c0 2.8 3 4.5 5.5 4-2 1-3 3.5-1 5 2 1.3 4-.5 4-3.5"/><path d="M12 10c3-5 8.5-5 8.5-.5 0 2.8-3 4.5-5.5 4 2 1 3 3.5 1 5-2 1.3-4-.5-4-3.5"/></svg>';
            case 'sparkburst':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2v5M12 17v5M2 12h5M17 12h5M5.2 5.2l3.4 3.4M15.4 15.4l3.4 3.4M18.8 5.2l-3.4 3.4M8.6 15.4l-3.4 3.4"/><circle cx="12" cy="12" r="2"/></svg>';
            case 'compass':
            case 'diamond':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2l3.5 6.5L22 12l-6.5 3.5L12 22l-3.5-6.5L2 12l6.5-3.5L12 2z"/></svg>';
            case 'ribbon':
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 13c3-5 6-5 9 0s6 5 9 0"/><path d="M3 17c3-5 6-5 9 0s6 5 9 0"/></svg>';
            case 'star':
            case 'sparkle':
            default:
                return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2.5l2.7 5.7 6.3.9-4.5 4.4 1.1 6.2L12 16.7l-5.6 3 1.1-6.2L3 9.1l6.3-.9L12 2.5z"/></svg>';
        }
    }
}

if (!function_exists('bc_festive_xmas_flag_catalog')) {
    /**
     * Exact inline SVG country flags from Christmas Design 2 & Design 3.
     */
    function bc_festive_xmas_flag_catalog() {
        $top = array(
            array('code' => 'NGN', 'name' => 'Nigeria', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="12" height="36" x="0" fill="#008751"/><rect width="12" height="36" x="12" fill="#ffffff"/><rect width="12" height="36" x="24" fill="#008751"/></svg>'),
            array('code' => 'USD', 'name' => 'United States', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#b22234"/><path d="M0 5h36M0 11h36M0 17h36M0 23h36M0 29h36" stroke="#fff" stroke-width="2.6"/><rect width="18" height="19" fill="#3c3b6e"/><circle cx="5" cy="5" r="1" fill="#fff"/><circle cx="11" cy="5" r="1" fill="#fff"/><circle cx="8" cy="9" r="1" fill="#fff"/><circle cx="5" cy="13" r="1" fill="#fff"/><circle cx="11" cy="13" r="1" fill="#fff"/></svg>'),
            array('code' => 'GBP', 'name' => 'United Kingdom', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#012169"/><path d="M0 0L36 36M36 0L0 36" stroke="#fff" stroke-width="6"/><path d="M0 0L36 36M36 0L0 36" stroke="#c8102e" stroke-width="2.5"/><path d="M18 0v36M0 18h36" stroke="#fff" stroke-width="10"/><path d="M18 0v36M0 18h36" stroke="#c8102e" stroke-width="6"/></svg>'),
            array('code' => 'EUR', 'name' => 'European Union', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#003399"/><g fill="#ffcc00"><circle cx="18" cy="8" r="1.4"/><circle cx="18" cy="28" r="1.4"/><circle cx="8" cy="18" r="1.4"/><circle cx="28" cy="18" r="1.4"/><circle cx="11" cy="11" r="1.4"/><circle cx="25" cy="11" r="1.4"/><circle cx="11" cy="25" r="1.4"/><circle cx="25" cy="25" r="1.4"/></g></svg>'),
            array('code' => 'CAD', 'name' => 'Canada', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="9" height="36" x="0" fill="#d80621"/><rect width="18" height="36" x="9" fill="#ffffff"/><rect width="9" height="36" x="27" fill="#d80621"/><path d="M18 10l2 5h4l-3 3 1 5-4-2.5L14 23l1-5-3-3h4z" fill="#d80621"/></svg>'),
            array('code' => 'GHS', 'name' => 'Ghana', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="12" y="0" fill="#ce1126"/><rect width="36" height="12" y="12" fill="#fcd116"/><rect width="36" height="12" y="24" fill="#006b3f"/><polygon points="18,13 19.5,17 23.5,17 20.2,19.3 21.4,23 18,20.7 14.6,23 15.8,19.3 12.5,17 16.5,17" fill="#000"/></svg>'),
            array('code' => 'KES', 'name' => 'Kenya', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="11" y="0" fill="#000"/><rect width="36" height="14" y="11" fill="#bb0000"/><rect width="36" height="11" y="25" fill="#006600"/><path d="M0 11h36M0 25h36" stroke="#fff" stroke-width="2"/><ellipse cx="18" cy="18" rx="4" ry="7" fill="#bb0000" stroke="#fff" stroke-width="1.2"/></svg>'),
            array('code' => 'ZAR', 'name' => 'South Africa', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="18" y="0" fill="#e03c31"/><rect width="36" height="18" y="18" fill="#001489"/><path d="M0 0L16 18L0 36" fill="#000"/><path d="M0 4L14 18L0 32M14 18H36" fill="none" stroke="#fff" stroke-width="7"/><path d="M0 4L14 18L0 32M14 18H36" fill="none" stroke="#007749" stroke-width="4.5"/></svg>'),
            array('code' => 'AED', 'name' => 'UAE', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="26" height="12" x="10" y="0" fill="#00732f"/><rect width="26" height="12" x="10" y="12" fill="#ffffff"/><rect width="26" height="12" x="10" y="24" fill="#000000"/><rect width="10" height="36" x="0" fill="#ff0000"/></svg>'),
            array('code' => 'RWF', 'name' => 'Rwanda', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="18" y="0" fill="#00a1de"/><rect width="36" height="9" y="18" fill="#fad201"/><rect width="36" height="9" y="27" fill="#20603d"/><circle cx="26" cy="9" r="3.2" fill="#fad201"/></svg>'),
            array('code' => 'INR', 'name' => 'India', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="12" y="0" fill="#ff9933"/><rect width="36" height="12" y="12" fill="#ffffff"/><rect width="36" height="12" y="24" fill="#138808"/><circle cx="18" cy="18" r="4" fill="none" stroke="#000080" stroke-width="1.4"/></svg>'),
            array('code' => 'AUD', 'name' => 'Australia', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#00008b"/><rect width="18" height="18" fill="#012169"/><path d="M9 0v18M0 9h18" stroke="#fff" stroke-width="4"/><path d="M9 0v18M0 9h18" stroke="#e4002b" stroke-width="2"/><circle cx="27" cy="11" r="1.6" fill="#fff"/><circle cx="25" cy="24" r="1.8" fill="#fff"/><circle cx="9" cy="27" r="2.2" fill="#fff"/></svg>'),
            array('code' => 'SGD', 'name' => 'Singapore', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="18" y="0" fill="#ef3340"/><rect width="36" height="18" y="18" fill="#ffffff"/><circle cx="11" cy="9" r="4.5" fill="#fff"/><circle cx="13" cy="9" r="3.8" fill="#ef3340"/></svg>'),
            array('code' => 'CHF', 'name' => 'Switzerland', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#d52b1e"/><path d="M18 8v20M8 18h20" stroke="#ffffff" stroke-width="6"/></svg>'),
            array('code' => 'EGP', 'name' => 'Egypt', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="12" y="0" fill="#ce1126"/><rect width="36" height="12" y="12" fill="#ffffff"/><rect width="36" height="12" y="24" fill="#000000"/><circle cx="18" cy="18" r="2.6" fill="#c09300"/></svg>'),
            array('code' => 'TZS', 'name' => 'Tanzania', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><polygon points="0,0 36,0 0,36" fill="#1eb53a"/><polygon points="36,0 36,36 0,36" fill="#00a3dd"/><path d="M0 36L36 0" stroke="#fcd116" stroke-width="9"/><path d="M0 36L36 0" stroke="#000000" stroke-width="5.5"/></svg>'),
        );
        $extra_top = array(
            array('code' => 'CNY', 'name' => 'China', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#de2910"/><polygon points="10,7 11.5,11.5 16,11.5 12.3,14 13.7,18.5 10,15.8 6.3,18.5 7.7,14 4,11.5 8.5,11.5" fill="#ffde00"/></svg>'),
            array('code' => 'UGX', 'name' => 'Uganda', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="6" y="0" fill="#000"/><rect width="36" height="6" y="6" fill="#fcdc04"/><rect width="36" height="6" y="12" fill="#d90000"/><rect width="36" height="6" y="18" fill="#000"/><rect width="36" height="6" y="24" fill="#fcdc04"/><rect width="36" height="6" y="30" fill="#d90000"/><circle cx="18" cy="18" r="4.5" fill="#fff"/></svg>'),
        );
        $left = array(
            array('code' => 'BRL', 'name' => 'Brazil', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#009c3b"/><polygon points="18,4 32,18 18,32 4,18" fill="#ffdf00"/><circle cx="18" cy="18" r="6.5" fill="#002776"/></svg>'),
            array('code' => 'EUR', 'name' => 'Germany', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="12" y="0" fill="#000000"/><rect width="36" height="12" y="12" fill="#dd0000"/><rect width="36" height="12" y="24" fill="#ffce00"/></svg>'),
            array('code' => 'EUR', 'name' => 'France', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="12" height="36" x="0" fill="#002395"/><rect width="12" height="36" x="12" fill="#ffffff"/><rect width="12" height="36" x="24" fill="#ed2939"/></svg>'),
            array('code' => 'JPY', 'name' => 'Japan', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#ffffff"/><circle cx="18" cy="18" r="7.5" fill="#bc002d"/></svg>'),
            $extra_top[1],
            array('code' => 'JMD', 'name' => 'Jamaica', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#009b3a"/><polygon points="0,0 18,18 0,36" fill="#000"/><polygon points="36,0 18,18 36,36" fill="#000"/><path d="M0 0L36 36M36 0L0 36" stroke="#fed100" stroke-width="5"/></svg>'),
            array('code' => 'SEK', 'name' => 'Sweden', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#006aa7"/><rect width="5" height="36" x="11" fill="#fecc02"/><rect width="36" height="5" y="15.5" fill="#fecc02"/></svg>'),
        );
        $right = array(
            $extra_top[0],
            array('code' => 'EUR', 'name' => 'Italy', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="12" height="36" x="0" fill="#009246"/><rect width="12" height="36" x="12" fill="#ffffff"/><rect width="12" height="36" x="24" fill="#ce2b37"/></svg>'),
            array('code' => 'EUR', 'name' => 'Spain', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="9" y="0" fill="#aa151b"/><rect width="36" height="18" y="9" fill="#f1bf00"/><rect width="36" height="9" y="27" fill="#aa151b"/></svg>'),
            array('code' => 'KRW', 'name' => 'South Korea', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#ffffff"/><path d="M18 11a7 7 0 0 1 0 14 3.5 3.5 0 0 1 0-7 3.5 3.5 0 0 0 0-7z" fill="#cd2e3a"/><path d="M18 25a7 7 0 0 1 0-14 3.5 3.5 0 0 1 0 7 3.5 3.5 0 0 0 0 7z" fill="#0047a0"/></svg>'),
            array('code' => 'MXN', 'name' => 'Mexico', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="12" height="36" x="0" fill="#006847"/><rect width="12" height="36" x="12" fill="#ffffff"/><rect width="12" height="36" x="24" fill="#ce1126"/><circle cx="18" cy="18" r="2.8" fill="#8c6239"/></svg>'),
            array('code' => 'EUR', 'name' => 'Ireland', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="12" height="36" x="0" fill="#169b62"/><rect width="12" height="36" x="12" fill="#ffffff"/><rect width="12" height="36" x="24" fill="#ff883e"/></svg>'),
            array('code' => 'NOK', 'name' => 'Norway', 'svg' => '<svg viewBox="0 0 36 36" aria-hidden="true"><rect width="36" height="36" fill="#ba0c2f"/><rect width="7" height="36" x="10" fill="#ffffff"/><rect width="36" height="7" y="14.5" fill="#ffffff"/><rect width="4" height="36" x="11.5" fill="#00205b"/><rect width="36" height="4" y="16" fill="#00205b"/></svg>'),
        );
        return array(
            'top_16' => $top,
            'top_18' => array_merge(array_slice($top, 0, 14), array($extra_top[0]), array_slice($top, 14), array($extra_top[1])),
            'left_7' => $left,
            'right_7' => $right,
        );
    }
}

if (!function_exists('bc_festive_render_christmas_layers')) {
    /**
     * Exact HTML/SVG visual layers for Christmas Design 1, Design 2 & Design 3.
     */
    function bc_festive_render_christmas_layers($festival, $design, $mode) {
        $flags = bc_festive_xmas_flag_catalog();
        $headline = $festival['headline'] ?? 'Merry Christmas & Season’s Greetings';
        $subline = $festival['subline'] ?? '';
        ob_start();
        if ($design === 'design_1'):
            // DESIGN 1: Nordic Solstice — Draped Rope & Bulbs, Floating Santa with Glowing Gift Pack, Snowfall
            $bulb_themes = array('gold', 'crimson', 'emerald', 'ice');
            $bulb_count = 18;
            ?>
            <div class="bc-xmas1-ambient" aria-hidden="true">
                <span class="bc-xmas1-ambient-emerald"></span>
                <span class="bc-xmas1-ambient-gold"></span>
            </div>

            <div class="bc-xmas1-garland" aria-label="Draped Rope and Christmas Light Bulbs">
                <svg class="bc-xmas1-rope" viewBox="0 0 1440 66" preserveAspectRatio="none" aria-hidden="true">
                    <path d="M -20 8 Q 126 48, 272 8 Q 418 48, 564 8 Q 710 48, 856 8 Q 1002 48, 1148 8 Q 1294 48, 1460 8" fill="none" stroke="rgba(243, 208, 138, 0.55)" stroke-width="1.8" stroke-linecap="round"/>
                    <path d="M -20 8 Q 126 48, 272 8 Q 418 48, 564 8 Q 710 48, 856 8 Q 1002 48, 1148 8 Q 1294 48, 1460 8" fill="none" stroke="rgba(255, 255, 255, 0.25)" stroke-width="1" stroke-dasharray="4 5" stroke-linecap="round"/>
                </svg>
                <div class="bc-xmas1-bulbs">
                    <?php for ($i = 0; $i < $bulb_count; $i++):
                        $norm = ($i + 0.5) / $bulb_count;
                        $x_pct = $norm * 100;
                        $seg = $norm * 5;
                        $t = $seg - floor($seg);
                        $y_px = (1 - $t) * (1 - $t) * 8 + 2 * (1 - $t) * $t * 48 + $t * $t * 8;
                        $tone = $bulb_themes[$i % 4];
                    ?>
                    <div class="bulb-unit bulb-tone--<?php echo $tone; ?>"
                         style="left:<?php echo number_format($x_pct, 2); ?>%;top:<?php echo number_format($y_px - 1, 2); ?>px;--bulb-dur:<?php echo number_format(3.3 + ($i % 4) * 0.45, 2); ?>s;--bulb-delay:<?php echo number_format(-($i * 0.32), 2); ?>s;--sway-dur:<?php echo number_format(3.8 + ($i % 3) * 0.5, 2); ?>s;--sway-delay:<?php echo number_format(-($i * 0.25), 2); ?>s;">
                        <span class="bulb-cap"></span>
                        <span class="bulb-lamp"></span>
                    </div>
                    <?php endfor; ?>
                </div>
            </div>

            <aside class="bc-xmas1-santa" data-bcx-santa="1" aria-label="Floating Santa Claus with Glowing Gifts">
                <button type="button" class="bc-xmas1-santa-close" data-bcx-close-santa="1" aria-label="Close Floating Santa" title="Close Santa">&#10005;</button>
                <div class="santa-float-bob">
                    <svg viewBox="0 0 210 245" aria-hidden="true">
                        <defs>
                            <radialGradient id="bcx1SantaSuit" cx="35%" cy="30%" r="70%">
                                <stop offset="0%" stop-color="#ff5a5f"/>
                                <stop offset="55%" stop-color="#dc2626"/>
                                <stop offset="100%" stop-color="#7f1d1d"/>
                            </radialGradient>
                            <linearGradient id="bcx1GreenSack" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#22c55e"/>
                                <stop offset="55%" stop-color="#15803d"/>
                                <stop offset="100%" stop-color="#052e16"/>
                            </linearGradient>
                            <linearGradient id="bcx1GoldBox" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#fef08a"/>
                                <stop offset="50%" stop-color="#f59e0b"/>
                                <stop offset="100%" stop-color="#b45309"/>
                            </linearGradient>
                            <radialGradient id="bcx1GiftHalo" cx="50%" cy="50%" r="50%">
                                <stop offset="0%" stop-color="#fef08a" stop-opacity="0.65"/>
                                <stop offset="55%" stop-color="#fbbf24" stop-opacity="0.22"/>
                                <stop offset="100%" stop-color="#fbbf24" stop-opacity="0"/>
                            </radialGradient>
                        </defs>
                        <g class="gift-glow-pack">
                            <circle cx="96" cy="118" r="76" fill="url(#bcx1GiftHalo)"/>
                            <path d="M24 92 C14 115, 18 158, 46 168 C74 176, 102 156, 106 124 C108 102, 86 84, 58 82 C40 81, 29 84, 24 92 Z" fill="url(#bcx1GreenSack)" stroke="#86efac" stroke-width="1.4"/>
                            <ellipse cx="64" cy="90" rx="34" ry="11" fill="#166534" stroke="#bbf7d0" stroke-width="1.2"/>
                            <path d="M46 124 L26 176 L37 180 L57 128 Z" fill="#dc2626"/>
                            <path d="M43 132 L54 136 M39 143 L50 147 M35 154 L46 158 M31 165 L42 169" stroke="#22c55e" stroke-width="4"/>
                            <path d="M58 128 L44 184 L55 187 L69 131 Z" fill="#16a34a"/>
                            <path d="M55 137 L66 140 M52 148 L63 151 M49 159 L60 162 M46 170 L57 173" stroke="#ef4444" stroke-width="4"/>
                            <polygon points="66,34 70,45 82,46 73,53 76,65 66,58 56,65 59,53 50,46 62,45" fill="#fde047" stroke="#fef9c3" stroke-width="1.2"/>
                            <path d="M36 78 L42 54 C44 45, 56 46, 55 56" fill="none" stroke="#ffffff" stroke-width="5.5" stroke-linecap="round"/>
                            <path d="M36 78 L42 54 C44 45, 56 46, 55 56" fill="none" stroke="#ef4444" stroke-width="5.5" stroke-dasharray="5 5" stroke-linecap="round"/>
                            <g transform="translate(68, 72)">
                                <circle cx="-6" cy="-7" r="4" fill="#b45309"/><circle cx="6" cy="-7" r="4" fill="#b45309"/>
                                <circle cx="0" cy="0" r="8.5" fill="#d97706"/><circle cx="0" cy="13" r="9.5" fill="#b45309"/>
                                <circle cx="-3" cy="-1" r="1.3" fill="#1e1b4b"/><circle cx="3" cy="-1" r="1.3" fill="#1e1b4b"/>
                                <circle cx="0" cy="1.8" r="2" fill="#451a03"/><path d="M-5 11 L5 11 L0 15 Z" fill="#ef4444"/>
                            </g>
                            <g transform="translate(114, 106)">
                                <rect x="0" y="10" width="48" height="44" rx="5" fill="url(#bcx1GoldBox)" stroke="#fef9c3" stroke-width="1.5"/>
                                <rect x="-2" y="4" width="52" height="9" rx="3" fill="#fde047" stroke="#fef9c3" stroke-width="1"/>
                                <rect x="20" y="4" width="8" height="50" fill="#dc2626"/><rect x="0" y="28" width="48" height="7" fill="#ef4444"/>
                                <path d="M24 4 C14 -6, 7 2, 24 5 C41 2, 34 -6, 24 4 Z" fill="#ef4444" stroke="#fecaca" stroke-width="1"/>
                                <circle cx="24" cy="4" r="3.5" fill="#b91c1c"/>
                            </g>
                        </g>
                        <path d="M92 195 L88 224 C88 229, 106 230, 108 223 L109 196 Z" fill="#451a03" stroke="#92400e" stroke-width="1.2"/>
                        <path d="M126 195 L132 224 C134 230, 152 228, 150 221 L143 195 Z" fill="#451a03" stroke="#92400e" stroke-width="1.2"/>
                        <rect x="93" y="208" width="10" height="6" rx="1.5" fill="#fbbf24"/><rect x="133" y="208" width="10" height="6" rx="1.5" fill="#fbbf24"/>
                        <path d="M88 168 L86 198 L112 198 L116 178 L122 198 L146 198 L140 168 Z" fill="url(#bcx1SantaSuit)"/>
                        <rect x="83" y="191" width="31" height="9" rx="4.5" fill="#f8fafc"/><rect x="118" y="191" width="31" height="9" rx="4.5" fill="#f8fafc"/>
                        <path d="M76 108 C72 135, 76 165, 82 175 L148 175 C152 158, 148 128, 138 108 Z" fill="url(#bcx1SantaSuit)"/>
                        <rect x="78" y="152" width="68" height="10" rx="2" fill="#1e293b"/>
                        <rect x="104" y="150" width="14" height="14" rx="2.5" fill="none" stroke="#fbbf24" stroke-width="3"/>
                        <rect x="74" y="168" width="76" height="9" rx="4.5" fill="#f8fafc"/>
                        <path d="M84 116 C68 124, 96 138, 116 136" fill="none" stroke="#dc2626" stroke-width="15" stroke-linecap="round"/>
                        <circle cx="116" cy="136" r="9.5" fill="#dc2626" stroke="#f8fafc" stroke-width="3"/>
                        <path d="M138 116 C158 124, 168 134, 158 142" fill="none" stroke="#dc2626" stroke-width="15" stroke-linecap="round"/>
                        <circle cx="158" cy="142" r="9.5" fill="#dc2626" stroke="#f8fafc" stroke-width="3"/>
                        <circle cx="114" cy="78" r="21" fill="#fed7aa"/>
                        <circle cx="101" cy="83" r="4" fill="#fb7185" opacity="0.55"/><circle cx="127" cy="83" r="4" fill="#fb7185" opacity="0.55"/>
                        <circle cx="114" cy="82" r="3.8" fill="#f87171"/>
                        <circle cx="106" cy="75" r="2.3" fill="#0f172a"/><circle cx="122" cy="75" r="2.3" fill="#0f172a"/>
                        <circle cx="106.8" cy="74.2" r="0.8" fill="#ffffff"/><circle cx="122.8" cy="74.2" r="0.8" fill="#ffffff"/>
                        <path d="M107 88 Q114 95 121 88 Z" fill="#991b1b"/>
                        <path d="M91 83 C88 106, 101 120, 114 120 C127 120, 140 106, 137 83 C129 88, 99 88, 91 83 Z" fill="#ffffff" stroke="#e2e8f0" stroke-width="1"/>
                        <path d="M96 86 C103 80, 112 83, 114 86 C116 83, 125 80, 132 86 C126 91, 117 89, 114 87 C111 89, 102 91, 96 86 Z" fill="#ffffff"/>
                        <circle cx="114" cy="82" r="3.8" fill="#f87171"/>
                        <path d="M90 65 C94 34, 132 30, 146 58 C136 58, 132 62, 134 66 Z" fill="url(#bcx1SantaSuit)"/>
                        <rect x="88" y="59" width="52" height="10" rx="5" fill="#ffffff"/>
                        <circle cx="148" cy="59" r="7.5" fill="#ffffff"/>
                    </svg>
                </div>
            </aside>

            <div class="bc-festive-hud bc-xmas-hud">
                <div class="bc-festive-pill bc-xmas-pill" title="<?php echo bc_festive_e($subline); ?>">
                    <span class="bc-xmas-dot" aria-hidden="true"></span>
                    <span class="bc-festive-pill-copy">
                        <strong class="bc-festive-pill-title"><?php echo bc_festive_e($headline); ?></strong>
                        <span class="bc-festive-pill-meta">Nordic Solstice · Season’s Greetings</span>
                    </span>
                    <div class="bc-xmas-actions">
                        <button type="button" class="bc-xmas-btn" data-bcx-toggle-gifts="1">Gifts: Glow Wave</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-toggle-santa="1">Hide Santa</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-toggle-dim="1">Candlelight Dim</button>
                    </div>
                    <?php if ($mode !== 'preview'): ?>
                        <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        elseif ($design === 'design_2'):
            // DESIGN 2: Cinematic Christmas — 3-Sided Country Flag String Lights, Hanging Father Christmas Baubles & Illuminated Tree
            $top16 = $flags['top_16'];
            $left7 = $flags['left_7'];
            $right7 = $flags['right_7'];
            ?>
            <div class="bc-xmas2-blooms" aria-hidden="true">
                <span class="ambient-bloom bloom-top-right"></span>
                <span class="ambient-bloom bloom-bottom-left"></span>
                <span class="volumetric-ray"></span>
            </div>

            <div class="bc-xmas2-top-garland" aria-label="Horizontal Country Flag String Lights">
                <svg class="bc-xmas-wire-svg" viewBox="0 0 1440 82" preserveAspectRatio="none" aria-hidden="true">
                    <defs>
                        <filter id="bcx2GarlandGlow" x="-10%" y="-20%" width="120%" height="140%">
                            <feGaussianBlur stdDeviation="2" result="blur"/>
                            <feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge>
                        </filter>
                    </defs>
                    <path d="M 0 10 Q 144 60, 288 10 Q 432 60, 576 10 Q 720 60, 864 10 Q 1008 60, 1152 10 Q 1296 60, 1440 10" fill="none" stroke="rgba(255, 255, 255, 0.56)" stroke-width="1.6" filter="url(#bcx2GarlandGlow)"/>
                </svg>
                <div class="bc-xmas2-top-layer" data-bcx-flag-layer="top">
                    <?php $cnt = count($top16); foreach ($top16 as $idx => $c):
                        $norm = ($idx + 0.5) / $cnt;
                        $phase = fmod($norm * 5, 1.0);
                        $y_px = 10 + sin($phase * M_PI) * 25;
                    ?>
                    <div class="ornament-node" data-bcx-idx="<?php echo $idx; ?>"
                         style="left:<?php echo number_format($norm * 100, 2); ?>%;top:<?php echo number_format($y_px - 1, 2); ?>px;--cycle-dur:4.2s;--cycle-delay:<?php echo number_format(-($idx * 0.36), 2); ?>s;--sway-dur:<?php echo number_format(4.2 + ($idx % 4) * 0.5, 2); ?>s;--sway-delay:<?php echo number_format(-($idx * 0.35), 2); ?>s;">
                        <span class="ornament-cap"></span>
                        <span class="ornament-bulb"><?php echo $c['svg']; ?></span>
                        <span class="ornament-tooltip tooltip-bottom"><?php echo bc_festive_e($c['code'] . ' • ' . $c['name']); ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <aside class="bc-xmas2-left-garland" aria-label="Left Vertical Country Flag Lights">
                <svg class="bc-xmas-wire-svg" viewBox="0 0 72 480" preserveAspectRatio="none" aria-hidden="true">
                    <path d="M 22 0 Q 52 80, 22 160 Q 52 240, 22 320 Q 52 400, 22 480" fill="none" stroke="rgba(255, 255, 255, 0.45)" stroke-width="1.5"/>
                </svg>
                <div class="bc-xmas2-side-layer" data-bcx-flag-layer="left">
                    <?php $lcnt = count($left7); foreach ($left7 as $idx => $c):
                        $norm_y = ($idx + 0.5) / $lcnt;
                        $phase = fmod($norm_y * 3, 1.0);
                        $x_px = 22 + sin($phase * M_PI) * 16;
                    ?>
                    <div class="ornament-node" data-bcx-idx="<?php echo $idx + 4; ?>"
                         style="left:<?php echo number_format($x_px, 2); ?>px;top:<?php echo number_format($norm_y * 100, 2); ?>%;--cycle-dur:4.2s;--cycle-delay:<?php echo number_format(-(($idx + 4) * 0.36), 2); ?>s;--sway-dur:<?php echo number_format(4.5 + ($idx % 3) * 0.6, 2); ?>s;--sway-delay:<?php echo number_format(-($idx * 0.45), 2); ?>s;">
                        <span class="ornament-cap"></span>
                        <span class="ornament-bulb"><?php echo $c['svg']; ?></span>
                        <span class="ornament-tooltip tooltip-right"><?php echo bc_festive_e($c['code'] . ' • ' . $c['name']); ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </aside>

            <aside class="bc-xmas2-right-garland" aria-label="Right Vertical Country Flag Lights">
                <svg class="bc-xmas-wire-svg" viewBox="0 0 72 480" preserveAspectRatio="none" aria-hidden="true">
                    <path d="M 50 0 Q 20 80, 50 160 Q 20 240, 50 320 Q 20 400, 50 480" fill="none" stroke="rgba(255, 255, 255, 0.45)" stroke-width="1.5"/>
                </svg>
                <div class="bc-xmas2-side-layer" data-bcx-flag-layer="right">
                    <?php $rcnt = count($right7); foreach ($right7 as $idx => $c):
                        $norm_y = ($idx + 0.5) / $rcnt;
                        $phase = fmod($norm_y * 3, 1.0);
                        $x_px = 50 - sin($phase * M_PI) * 16;
                    ?>
                    <div class="ornament-node" data-bcx-idx="<?php echo $idx + 11; ?>"
                         style="left:<?php echo number_format($x_px, 2); ?>px;top:<?php echo number_format($norm_y * 100, 2); ?>%;--cycle-dur:4.2s;--cycle-delay:<?php echo number_format(-(($idx + 11) * 0.36), 2); ?>s;--sway-dur:<?php echo number_format(4.5 + ($idx % 3) * 0.6, 2); ?>s;--sway-delay:<?php echo number_format(-($idx * 0.45), 2); ?>s;">
                        <span class="ornament-cap"></span>
                        <span class="ornament-bulb"><?php echo $c['svg']; ?></span>
                        <span class="ornament-tooltip tooltip-left"><?php echo bc_festive_e($c['code'] . ' • ' . $c['name']); ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </aside>

            <!-- Hanging Left Crimson Father Christmas Bauble -->
            <div class="bc-xmas2-bauble bc-xmas2-bauble--left santa-bauble-swing-1" aria-hidden="true">
                <svg width="78" height="126" viewBox="0 0 78 126">
                    <defs>
                        <radialGradient id="bcx2CrimsonBauble" cx="35%" cy="30%" r="70%">
                            <stop offset="0%" stop-color="#ff6b6b"/><stop offset="45%" stop-color="#dc2626"/>
                            <stop offset="85%" stop-color="#991b1b"/><stop offset="100%" stop-color="#450a0a"/>
                        </radialGradient>
                        <linearGradient id="bcx2GoldCap" x1="0%" y1="0%" x2="100%" y2="0%">
                            <stop offset="0%" stop-color="#b45309"/><stop offset="50%" stop-color="#fde68a"/><stop offset="100%" stop-color="#92400e"/>
                        </linearGradient>
                        <clipPath id="bcx2SantaClipLeft"><circle cx="39" cy="82" r="24"/></clipPath>
                    </defs>
                    <line x1="39" y1="0" x2="39" y2="44" stroke="rgba(254,240,138,0.75)" stroke-width="1.5"/>
                    <path d="M39 42 C30 35, 25 43, 39 45 C53 43, 48 35, 39 42 Z" fill="#f59e0b"/>
                    <rect x="32" y="44" width="14" height="7" rx="2" fill="url(#bcx2GoldCap)"/>
                    <circle cx="39" cy="82" r="32" fill="url(#bcx2CrimsonBauble)" stroke="rgba(254,240,138,0.45)" stroke-width="1.5"/>
                    <circle cx="39" cy="82" r="25" fill="#1e1b4b" stroke="#fbbf24" stroke-width="1.6"/>
                    <g clip-path="url(#bcx2SantaClipLeft)">
                        <circle cx="39" cy="82" r="24" fill="#2e1a7a"/>
                        <circle cx="25" cy="70" r="1.2" fill="#fff" opacity="0.8"/>
                        <circle cx="53" cy="72" r="1.4" fill="#fff" opacity="0.8"/>
                        <circle cx="23" cy="86" r="1" fill="#fde68a" opacity="0.8"/>
                        <path d="M18 106 C20 94, 58 94, 60 106 Z" fill="#dc2626"/>
                        <rect x="36" y="95" width="6" height="11" fill="#ffffff"/>
                        <circle cx="39" cy="81" r="10" fill="#fed7aa"/>
                        <circle cx="35.5" cy="79" r="1.3" fill="#1e1b4b"/><circle cx="42.5" cy="79" r="1.3" fill="#1e1b4b"/>
                        <circle cx="33" cy="82.5" r="2.2" fill="#fb7185" opacity="0.65"/><circle cx="45" cy="82.5" r="2.2" fill="#fb7185" opacity="0.65"/>
                        <path d="M28 82 C27 95, 34 101, 39 101 C44 101, 51 95, 50 82 C46 86, 32 86, 28 82 Z" fill="#ffffff"/>
                        <path d="M32 84 Q39 81 46 84 Q43 87 39 85 Q35 87 32 84 Z" fill="#f8fafc"/>
                        <circle cx="39" cy="81.5" r="2.1" fill="#f87171"/>
                        <path d="M29 73 C31 61, 47 60, 52 70 C48 70, 47 72, 48 74 Z" fill="#ef4444"/>
                        <rect x="28" y="71" width="22" height="4.5" rx="2.2" fill="#ffffff"/><circle cx="53" cy="70" r="3.2" fill="#ffffff"/>
                    </g>
                    <ellipse cx="28" cy="68" rx="6" ry="10" transform="rotate(-28 28 68)" fill="rgba(255,255,255,0.35)"/>
                </svg>
            </div>

            <!-- Hanging Right Royal Gold Father Christmas Bauble -->
            <div class="bc-xmas2-bauble bc-xmas2-bauble--right santa-bauble-swing-2" aria-hidden="true">
                <svg width="84" height="136" viewBox="0 0 84 136">
                    <defs>
                        <radialGradient id="bcx2GoldBauble" cx="35%" cy="28%" r="70%">
                            <stop offset="0%" stop-color="#fef08a"/><stop offset="45%" stop-color="#f59e0b"/>
                            <stop offset="85%" stop-color="#b45309"/><stop offset="100%" stop-color="#78350f"/>
                        </radialGradient>
                        <clipPath id="bcx2SantaClipRight"><circle cx="42" cy="88" r="25"/></clipPath>
                    </defs>
                    <line x1="42" y1="0" x2="42" y2="48" stroke="rgba(255,255,255,0.75)" stroke-width="1.5"/>
                    <path d="M42 46 C32 39, 27 47, 42 49 C57 47, 52 39, 42 46 Z" fill="#ef4444"/>
                    <rect x="35" y="48" width="14" height="7" rx="2" fill="#fde68a"/>
                    <circle cx="42" cy="88" r="34" fill="url(#bcx2GoldBauble)" stroke="rgba(255,255,255,0.65)" stroke-width="1.5"/>
                    <circle cx="42" cy="88" r="26" fill="#064e3b" stroke="#ffffff" stroke-width="1.6"/>
                    <g clip-path="url(#bcx2SantaClipRight)">
                        <circle cx="42" cy="88" r="25" fill="#065f46"/>
                        <circle cx="28" cy="75" r="1.3" fill="#fde047"/><circle cx="56" cy="77" r="1.3" fill="#fde047"/>
                        <path d="M20 113 C23 100, 61 100, 64 113 Z" fill="#dc2626"/>
                        <circle cx="42" cy="87" r="10.5" fill="#fed7aa"/>
                        <circle cx="38" cy="85" r="1.4" fill="#1e1b4b"/>
                        <path d="M44 85 Q46.5 83.2 49 85" fill="none" stroke="#1e1b4b" stroke-width="1.5" stroke-linecap="round"/>
                        <circle cx="35.5" cy="88.5" r="2.2" fill="#fb7185" opacity="0.65"/><circle cx="48.5" cy="88.5" r="2.2" fill="#fb7185" opacity="0.65"/>
                        <path d="M30 88 C29 102, 36 108, 42 108 C48 108, 55 102, 54 88 C49 92, 35 92, 30 88 Z" fill="#ffffff"/>
                        <circle cx="42" cy="87.5" r="2.2" fill="#ef4444"/>
                        <path d="M31 78 C33 65, 50 64, 56 75 C51 75, 50 77, 51 79 Z" fill="#dc2626"/>
                        <rect x="30" y="76" width="24" height="4.8" rx="2.4" fill="#ffffff"/><circle cx="57" cy="75" r="3.4" fill="#ffffff"/>
                    </g>
                    <ellipse cx="30" cy="73" rx="6" ry="10.5" transform="rotate(-28 30 73)" fill="rgba(255,255,255,0.4)"/>
                </svg>
            </div>

            <!-- Illuminated Cinematic Christmas Tree -->
            <aside class="bc-xmas2-tree" data-bcx-tree="1" aria-label="Illuminated Christmas Tree">
                <button type="button" class="bc-xmas1-santa-close" data-bcx-close-tree="1" aria-label="Close Christmas Tree" title="Hide Tree">&#10005;</button>
                <svg viewBox="0 0 360 410" aria-hidden="true">
                    <defs>
                        <linearGradient id="bcx2TreeTier1" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#10b981"/><stop offset="50%" stop-color="#047857"/><stop offset="100%" stop-color="#064e3b"/></linearGradient>
                        <linearGradient id="bcx2TreeTier2" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#059669"/><stop offset="55%" stop-color="#065f46"/><stop offset="100%" stop-color="#022c22"/></linearGradient>
                        <linearGradient id="bcx2TreeTier3" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#047857"/><stop offset="55%" stop-color="#064e3b"/><stop offset="100%" stop-color="#022c22"/></linearGradient>
                        <linearGradient id="bcx2GoldGarland" x1="0%" y1="0%" x2="100%" y2="0%"><stop offset="0%" stop-color="#f59e0b"/><stop offset="50%" stop-color="#fef08a"/><stop offset="100%" stop-color="#d97706"/></linearGradient>
                        <linearGradient id="bcx2TrunkGrad" x1="0%" y1="0%" x2="100%" y2="0%"><stop offset="0%" stop-color="#451a03"/><stop offset="50%" stop-color="#78350f"/><stop offset="100%" stop-color="#451a03"/></linearGradient>
                    </defs>
                    <ellipse cx="180" cy="382" rx="135" ry="18" fill="rgba(15, 10, 56, 0.65)"/>
                    <ellipse cx="180" cy="378" rx="112" ry="12" fill="rgba(255, 255, 255, 0.16)"/>
                    <rect x="162" y="330" width="36" height="48" rx="5" fill="url(#bcx2TrunkGrad)"/>
                    <path d="M180 185 L52 336 Q115 352 180 340 Q245 352 308 336 Z" fill="url(#bcx2TreeTier3)" stroke="rgba(167,243,208,0.22)" stroke-width="1.5"/>
                    <path d="M52 336 Q78 344 102 338 Q128 346 154 340 Q180 346 206 340 Q232 346 258 338 Q282 344 308 336" fill="none" stroke="rgba(255,255,255,0.55)" stroke-width="3" stroke-linecap="round"/>
                    <path d="M180 130 L74 268 Q127 282 180 272 Q233 282 286 268 Z" fill="url(#bcx2TreeTier2)" stroke="rgba(167,243,208,0.25)" stroke-width="1.5"/>
                    <path d="M74 268 Q105 276 135 270 Q180 278 225 270 Q255 276 286 268" fill="none" stroke="rgba(255,255,255,0.6)" stroke-width="2.8" stroke-linecap="round"/>
                    <path d="M180 82 L98 202 Q139 214 180 205 Q221 214 262 202 Z" fill="url(#bcx2TreeTier1)" stroke="rgba(167,243,208,0.28)" stroke-width="1.5"/>
                    <path d="M98 202 Q138 212 180 205 Q222 212 262 202" fill="none" stroke="rgba(255,255,255,0.65)" stroke-width="2.5" stroke-linecap="round"/>
                    <path d="M180 42 L124 136 Q152 145 180 138 Q208 145 236 136 Z" fill="url(#bcx2TreeTier1)" stroke="rgba(209,250,229,0.35)" stroke-width="1.5"/>
                    <path d="M142 112 Q180 132 218 112" fill="none" stroke="url(#bcx2GoldGarland)" stroke-width="3.2" stroke-linecap="round"/>
                    <path d="M114 176 Q180 206 246 176" fill="none" stroke="url(#bcx2GoldGarland)" stroke-width="3.6" stroke-linecap="round"/>
                    <path d="M90 244 Q180 282 270 244" fill="none" stroke="url(#bcx2GoldGarland)" stroke-width="4" stroke-linecap="round"/>
                    <path d="M68 312 Q180 354 292 312" fill="none" stroke="url(#bcx2GoldGarland)" stroke-width="4.2" stroke-linecap="round"/>
                    <g>
                        <circle cx="155" cy="118" r="4" fill="#fef08a" class="tree-fairy-bulb" style="animation-delay:0s;"/>
                        <circle cx="182" cy="124" r="4.2" fill="#f87171" class="tree-fairy-bulb" style="animation-delay:.4s;"/>
                        <circle cx="206" cy="117" r="4" fill="#93c5fd" class="tree-fairy-bulb" style="animation-delay:.8s;"/>
                        <circle cx="128" cy="182" r="4.5" fill="#f472b6" class="tree-fairy-bulb" style="animation-delay:.2s;"/>
                        <circle cx="162" cy="192" r="4.8" fill="#fde047" class="tree-fairy-bulb" style="animation-delay:.6s;"/>
                        <circle cx="198" cy="191" r="4.5" fill="#60a5fa" class="tree-fairy-bulb" style="animation-delay:1s;"/>
                        <circle cx="232" cy="181" r="4.5" fill="#fb923c" class="tree-fairy-bulb" style="animation-delay:1.4s;"/>
                        <circle cx="105" cy="251" r="5" fill="#fde047" class="tree-fairy-bulb" style="animation-delay:.3s;"/>
                        <circle cx="145" cy="264" r="5" fill="#f87171" class="tree-fairy-bulb" style="animation-delay:.7s;"/>
                        <circle cx="185" cy="266" r="5.2" fill="#a78bfa" class="tree-fairy-bulb" style="animation-delay:1.1s;"/>
                        <circle cx="224" cy="262" r="5" fill="#34d399" class="tree-fairy-bulb" style="animation-delay:1.5s;"/>
                        <circle cx="258" cy="249" r="5" fill="#fef08a" class="tree-fairy-bulb" style="animation-delay:1.9s;"/>
                        <circle cx="85" cy="318" r="5.2" fill="#60a5fa" class="tree-fairy-bulb" style="animation-delay:.5s;"/>
                        <circle cx="132" cy="332" r="5.5" fill="#fde047" class="tree-fairy-bulb" style="animation-delay:.9s;"/>
                        <circle cx="180" cy="336" r="5.5" fill="#f87171" class="tree-fairy-bulb" style="animation-delay:1.3s;"/>
                        <circle cx="228" cy="331" r="5.5" fill="#fef08a" class="tree-fairy-bulb" style="animation-delay:1.7s;"/>
                        <circle cx="274" cy="317" r="5.2" fill="#f472b6" class="tree-fairy-bulb" style="animation-delay:2.1s;"/>
                    </g>
                    <g transform="translate(136, 152)"><circle cx="0" cy="0" r="12" fill="#dc2626" stroke="#fde68a" stroke-width="1.4"/><circle cx="0" cy="1" r="6.5" fill="#fed7aa"/><path d="M-6 2 C-6 8, 6 8, 6 2 Z" fill="#ffffff"/><path d="M-6 -3 L0 -10 L6 -3 Z" fill="#ef4444"/><rect x="-6.5" y="-4" width="13" height="2.4" rx="1" fill="#fff"/></g>
                    <g transform="translate(222, 224)"><circle cx="0" cy="0" r="13" fill="#b91c1c" stroke="#fde68a" stroke-width="1.4"/><circle cx="0" cy="1" r="7" fill="#fed7aa"/><path d="M-6.5 2 C-6.5 9, 6.5 9, 6.5 2 Z" fill="#ffffff"/><path d="M-6.5 -3 L0 -11 L6.5 -3 Z" fill="#dc2626"/><rect x="-7" y="-4" width="14" height="2.5" rx="1" fill="#fff"/></g>
                    <g transform="translate(124, 294)"><circle cx="0" cy="0" r="13" fill="#d97706" stroke="#ffffff" stroke-width="1.4"/><circle cx="0" cy="1" r="7" fill="#fed7aa"/><path d="M-6.5 2 C-6.5 9, 6.5 9, 6.5 2 Z" fill="#ffffff"/><path d="M-6.5 -3 L0 -11 L6.5 -3 Z" fill="#dc2626"/><rect x="-7" y="-4" width="14" height="2.5" rx="1" fill="#fff"/></g>
                    <g transform="translate(96, 344)"><rect x="0" y="6" width="38" height="30" rx="4" fill="#dc2626" stroke="rgba(255,255,255,0.25)"/><rect x="-2" y="2" width="42" height="7" rx="2" fill="#ef4444"/><rect x="16" y="2" width="6" height="34" fill="#fde047"/><path d="M19 2 C13 -5, 9 1, 19 2 C29 1, 25 -5, 19 2 Z" fill="#fef08a"/></g>
                    <g transform="translate(224, 346)"><rect x="0" y="6" width="40" height="28" rx="4" fill="#4f46e5" stroke="rgba(255,255,255,0.3)"/><rect x="-2" y="2" width="44" height="7" rx="2" fill="#6366f1"/><rect x="17" y="2" width="6" height="32" fill="#fbbf24"/><path d="M20 2 C14 -5, 10 1, 20 2 C30 1, 26 -5, 20 2 Z" fill="#fde68a"/></g>
                    <g class="tree-star-glow">
                        <line x1="180" y1="6" x2="180" y2="62" stroke="rgba(254,240,138,0.65)" stroke-width="2" stroke-linecap="round"/>
                        <line x1="152" y1="34" x2="208" y2="34" stroke="rgba(254,240,138,0.65)" stroke-width="2" stroke-linecap="round"/>
                        <polygon points="180,10 187,26 205,28 191,40 195,57 180,48 165,57 169,40 155,28 173,26" fill="#fde047" stroke="#ffffff" stroke-width="1.5" stroke-linejoin="round"/>
                    </g>
                </svg>
            </aside>

            <div class="bc-festive-hud bc-xmas-hud">
                <div class="bc-festive-pill bc-xmas-pill" title="<?php echo bc_festive_e($subline); ?>">
                    <span class="bc-xmas-dot" aria-hidden="true"></span>
                    <span class="bc-festive-pill-copy">
                        <strong class="bc-festive-pill-title"><?php echo bc_festive_e($headline); ?></strong>
                        <span class="bc-festive-pill-meta">Cinematic Christmas · Hover flags</span>
                    </span>
                    <div class="bc-xmas-actions">
                        <button type="button" class="bc-xmas-btn" data-bcx-cycle-wave="1">Lights: Gentle Twinkle</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-toggle-tree="1">Hide Tree</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-toggle-dim="1">Dim</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-gust="1">Snow Gust</button>
                    </div>
                    <?php if ($mode !== 'preview'): ?>
                        <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        else:
            // DESIGN 3: Cinematic Holiday — 18-Flag Catenary Silver Garland, Floating Spark Star Mascot & Bokeh Snow
            $top18 = $flags['top_18'];
            ?>
            <div class="bc-xmas3-blooms" aria-hidden="true">
                <span class="ambient-bloom bloom-1"></span>
                <span class="ambient-bloom bloom-2"></span>
            </div>

            <div class="bc-xmas3-garland" aria-label="Festive Global Currency Garland">
                <svg class="bc-xmas-wire-svg" viewBox="0 0 1440 86" preserveAspectRatio="none" aria-hidden="true">
                    <defs>
                        <filter id="bcx3WireGlow" x="-10%" y="-20%" width="120%" height="140%">
                            <feGaussianBlur stdDeviation="2.2" result="blur"/>
                            <feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge>
                        </filter>
                    </defs>
                    <path d="M 0 10 Q 120 62, 240 10 Q 360 62, 480 10 Q 600 62, 720 10 Q 840 62, 960 10 Q 1080 62, 1200 10 Q 1320 62, 1440 10" fill="none" stroke="rgba(255, 255, 255, 0.58)" stroke-width="1.6" filter="url(#bcx3WireGlow)"/>
                </svg>
                <div class="bc-xmas3-layer" data-bcx-flag-layer="top18">
                    <?php $cnt18 = count($top18); foreach ($top18 as $idx => $c):
                        $norm = ($idx + 0.5) / $cnt18;
                        $phase = fmod($norm * 6, 1.0);
                        $y_px = 10 + sin($phase * M_PI) * 26;
                    ?>
                    <div class="ornament-node" data-bcx-idx="<?php echo $idx; ?>"
                         style="left:<?php echo number_format($norm * 100, 2); ?>%;top:<?php echo number_format($y_px - 1, 2); ?>px;--cycle-dur:4.2s;--cycle-delay:<?php echo number_format(-($idx * 0.38), 2); ?>s;--sway-dur:<?php echo number_format(4.2 + ($idx % 4) * 0.55, 2); ?>s;--sway-delay:<?php echo number_format(-($idx * 0.4), 2); ?>s;">
                        <span class="ornament-cap ornament-cap--silver"></span>
                        <span class="ornament-bulb"><?php echo $c['svg']; ?></span>
                        <span class="ornament-tooltip tooltip-bottom"><?php echo bc_festive_e($c['code'] . ' • ' . $c['name']); ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <aside class="bc-xmas3-mascot" data-bcx-mascot="1" aria-label="Floating Spark Star Mascot">
                <button type="button" class="bc-xmas1-santa-close" data-bcx-close-mascot="1" aria-label="Close Spark Mascot" title="Hide Spark">&#10005;</button>
                <div class="animate-mascot bc-xmas3-mascot-wrap">
                    <div class="bc-xmas3-star">
                        <svg viewBox="0 0 140 140" aria-hidden="true">
                            <defs>
                                <radialGradient id="bcx3StarBody" cx="45%" cy="40%" r="60%">
                                    <stop offset="0%" stop-color="#ffe299"/><stop offset="45%" stop-color="#c4a7ff"/><stop offset="100%" stop-color="#6e54e8"/>
                                </radialGradient>
                                <linearGradient id="bcx3HatGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                    <stop offset="0%" stop-color="#a78bfa"/><stop offset="100%" stop-color="#5b3fd6"/>
                                </linearGradient>
                            </defs>
                            <path d="M70 22 L84 52 L117 56 L92 79 L99 112 L70 95 L41 112 L48 79 L23 56 L56 52 Z" fill="url(#bcx3StarBody)" stroke="rgba(255,255,255,0.5)" stroke-width="2" stroke-linejoin="round"/>
                            <circle cx="60" cy="69" r="3.2" fill="#1e1266"/><circle cx="80" cy="69" r="3.2" fill="#1e1266"/>
                            <circle cx="61" cy="68" r="1" fill="#ffffff"/><circle cx="81" cy="68" r="1" fill="#ffffff"/>
                            <ellipse cx="53" cy="75" rx="4.5" ry="2.6" fill="#ff8fab" opacity="0.7"/><ellipse cx="87" cy="75" rx="4.5" ry="2.6" fill="#ff8fab" opacity="0.7"/>
                            <path d="M66 75 Q70 79 74 75" fill="none" stroke="#1e1266" stroke-width="2.2" stroke-linecap="round"/>
                            <path d="M54 36 C56 16, 78 12, 92 24 C86 27, 83 33, 84 38 Z" fill="url(#bcx3HatGrad)"/>
                            <rect x="51" y="34" width="36" height="8" rx="4" fill="#ffffff"/><circle cx="94" cy="24" r="5.5" fill="#ffffff"/>
                            <path d="M26 76 Q10 92 -8 84" fill="none" stroke="rgba(255,255,255,0.75)" stroke-width="1.5"/>
                            <circle cx="16" cy="84" r="3.5" fill="#fde047"/><circle cx="4" cy="87" r="3.5" fill="#93c5fd"/><circle cx="-8" cy="84" r="3.5" fill="#f9a8d4"/>
                        </svg>
                    </div>
                    <div class="bc-xmas3-bubble">
                        <strong>Hi, I’m Spark!</strong> Hover the glowing flags above to celebrate!
                    </div>
                </div>
            </aside>

            <div class="bc-festive-hud bc-xmas-hud">
                <div class="bc-festive-pill bc-xmas-pill" title="<?php echo bc_festive_e($subline); ?>">
                    <span class="bc-xmas-dot" aria-hidden="true"></span>
                    <span class="bc-festive-pill-copy">
                        <strong class="bc-festive-pill-title"><?php echo bc_festive_e($headline); ?></strong>
                        <span class="bc-festive-pill-meta">Cinematic Holiday · Spark &amp; Flags</span>
                    </span>
                    <div class="bc-xmas-actions">
                        <button type="button" class="bc-xmas-btn" data-bcx-cycle-wave3="1">Wave: Gentle Twinkle</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-toggle-mascot="1">Hide Spark</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-toggle-dim="1">Dim</button>
                        <button type="button" class="bc-xmas-btn" data-bcx-gust="1">Snow Gust</button>
                    </div>
                    <?php if ($mode !== 'preview'): ?>
                        <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        endif;
        return ob_get_clean();
    }
}

if (!function_exists('bc_festive_new_year_pair')) {
    /**
     * Compute automated [outgoing_year, incoming_year] for New Year celebrations.
     * Jan 1–15 uses (year - 1) -> year; all other dates (including Dec 27–31) use year -> (year + 1).
     * When $festival carries a resolved 'peak_ts' (Jan 1 of the target year), honor it directly.
     */
    function bc_festive_new_year_pair($festival = null, $timestamp = null) {
        if (is_array($festival) && !empty($festival['peak_ts'])) {
            $incoming = (int)date('Y', (int)$festival['peak_ts']);
            return array($incoming - 1, $incoming);
        }
        $ts = ($timestamp !== null) ? (int)$timestamp : time();
        $y = (int)date('Y', $ts);
        $m = (int)date('n', $ts);
        $d = (int)date('j', $ts);
        if ($m === 1 && $d <= 15) {
            return array($y - 1, $y);
        }
        return array($y, $y + 1);
    }
}

if (!function_exists('bc_festive_render_ny_garland')) {
    /**
     * Render the 18-country draped flag light garland shared across all 3 New Year designs.
     */
    function bc_festive_render_ny_garland($wire_id = 'bcnyWireGlow', $wire_stroke = 'rgba(255, 255, 255, 0.52)', $cap_class = 'ornament-cap--silver') {
        $flags = bc_festive_xmas_flag_catalog();
        $top18 = $flags['top_18'];
        ob_start();
        ?>
        <div class="bc-xmas3-garland bc-ny-garland" aria-label="Global New Year Country Flag Lights">
            <svg class="bc-xmas-wire-svg" viewBox="0 0 1440 86" preserveAspectRatio="none" aria-hidden="true">
                <defs>
                    <filter id="<?php echo bc_festive_e($wire_id); ?>" x="-10%" y="-20%" width="120%" height="140%">
                        <feGaussianBlur stdDeviation="2.2" result="blur"/>
                        <feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge>
                    </filter>
                </defs>
                <path d="M 0 10 Q 120 62, 240 10 Q 360 62, 480 10 Q 600 62, 720 10 Q 840 62, 960 10 Q 1080 62, 1200 10 Q 1320 62, 1440 10"
                      fill="none" stroke="<?php echo bc_festive_e($wire_stroke); ?>" stroke-width="1.6"
                      filter="url(#<?php echo bc_festive_e($wire_id); ?>)"/>
            </svg>
            <div class="bc-xmas3-layer" data-bcny-flag-layer="top18">
                <?php $cnt18 = count($top18); foreach ($top18 as $idx => $c):
                    $norm = ($idx + 0.5) / $cnt18;
                    $phase = fmod($norm * 6, 1.0);
                    $y_px = 10 + sin($phase * M_PI) * 26;
                ?>
                <div class="ornament-node" data-bcny-idx="<?php echo $idx; ?>"
                     style="left:<?php echo number_format($norm * 100, 2); ?>%;top:<?php echo number_format($y_px - 1, 2); ?>px;--cycle-dur:4.2s;--cycle-delay:<?php echo number_format(-($idx * 0.36), 2); ?>s;--sway-dur:<?php echo number_format(4.2 + ($idx % 4) * 0.55, 2); ?>s;--sway-delay:<?php echo number_format(-($idx * 0.4), 2); ?>s;">
                    <span class="ornament-cap <?php echo bc_festive_e($cap_class); ?>"></span>
                    <span class="ornament-bulb"><?php echo $c['svg']; ?></span>
                    <span class="ornament-tooltip tooltip-bottom"><?php echo bc_festive_e($c['code'] . ' • ' . $c['name']); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
}

if (!function_exists('bc_festive_render_ny_spark')) {
    /**
     * Render the floating Spark Star Mascot for New Year designs ('party_hat' or 'crown').
     */
    function bc_festive_render_ny_spark($hat_type, $uid, $bubble_html) {
        $is_crown = ($hat_type === 'crown');
        ob_start();
        ?>
        <aside class="bc-xmas3-mascot bc-ny-mascot" data-bcny-mascot="1" aria-label="Floating Spark Star Mascot">
            <button type="button" class="bc-xmas1-santa-close" data-bcny-close-mascot="1" aria-label="Close Spark Mascot" title="Hide Spark">&#10005;</button>
            <div class="animate-mascot bc-xmas3-mascot-wrap">
                <div class="bc-xmas3-star">
                    <svg viewBox="0 0 140 140" aria-hidden="true">
                        <defs>
                            <radialGradient id="<?php echo bc_festive_e($uid); ?>StarBody" cx="45%" cy="40%" r="60%">
                                <stop offset="0%" stop-color="#ffe299"/>
                                <stop offset="45%" stop-color="#c4a7ff"/>
                                <stop offset="100%" stop-color="#6e54e8"/>
                            </radialGradient>
                            <linearGradient id="<?php echo bc_festive_e($uid); ?>HeadgearGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#fde68a"/>
                                <stop offset="50%" stop-color="#f59e0b"/>
                                <stop offset="100%" stop-color="#92400e"/>
                            </linearGradient>
                            <linearGradient id="<?php echo bc_festive_e($uid); ?>PartyHatGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#fde047"/>
                                <stop offset="45%" stop-color="#7c5cf6"/>
                                <stop offset="100%" stop-color="#3b20b8"/>
                            </linearGradient>
                        </defs>
                        <path d="M70 22 L84 52 L117 56 L92 79 L99 112 L70 95 L41 112 L48 79 L23 56 L56 52 Z"
                              fill="url(#<?php echo bc_festive_e($uid); ?>StarBody)" stroke="rgba(255,255,255,0.55)" stroke-width="2" stroke-linejoin="round"/>
                        <circle cx="60" cy="69" r="3.2" fill="#1e1266"/><circle cx="80" cy="69" r="3.2" fill="#1e1266"/>
                        <circle cx="61" cy="68" r="1" fill="#ffffff"/><circle cx="81" cy="68" r="1" fill="#ffffff"/>
                        <ellipse cx="53" cy="75" rx="4.5" ry="2.6" fill="#ff8fab" opacity="0.72"/>
                        <ellipse cx="87" cy="75" rx="4.5" ry="2.6" fill="#ff8fab" opacity="0.72"/>
                        <path d="M66 75 Q70 79 74 75" fill="none" stroke="#1e1266" stroke-width="2.2" stroke-linecap="round"/>
                        <?php if ($is_crown): ?>
                            <path d="M52 38 L56 20 L65 29 L70 16 L75 29 L84 20 L88 38 Z"
                                  fill="url(#<?php echo bc_festive_e($uid); ?>HeadgearGrad)" stroke="#fef9c3" stroke-width="1.3" stroke-linejoin="round"/>
                            <circle cx="56" cy="19" r="2.2" fill="#fde047"/>
                            <circle cx="70" cy="15" r="2.6" fill="#fb7185"/>
                            <circle cx="84" cy="19" r="2.2" fill="#fde047"/>
                            <circle cx="70" cy="31" r="2.2" fill="#a855f7"/>
                        <?php else: ?>
                            <path d="M53 38 L72 9 L87 38 Z"
                                  fill="url(#<?php echo bc_festive_e($uid); ?>PartyHatGrad)" stroke="#fde68a" stroke-width="1.4" stroke-linejoin="round"/>
                            <path d="M58 30 L80 24" stroke="#fde047" stroke-width="2.2" stroke-linecap="round" opacity="0.85"/>
                            <rect x="51" y="35" width="38" height="6.5" rx="3.2" fill="#fde68a"/>
                            <circle cx="72" cy="8" r="4.5" fill="#fef08a"/>
                        <?php endif; ?>
                        <path d="M26 76 Q10 92 -8 84" fill="none" stroke="rgba(255,255,255,0.75)" stroke-width="1.5"/>
                        <circle cx="16" cy="84" r="3.5" fill="#fde047"/>
                        <circle cx="4" cy="87" r="3.5" fill="#c084fc"/>
                        <circle cx="-8" cy="84" r="3.5" fill="#f472b6"/>
                    </svg>
                </div>
                <div class="bc-xmas3-bubble bc-ny-bubble" data-bcny-bubble="1">
                    <?php echo $bubble_html; ?>
                </div>
            </div>
        </aside>
        <?php
        return ob_get_clean();
    }
}

if (!function_exists('bc_festive_render_new_year_layers')) {
    /**
     * Render all 3 bespoke New Year Celebration designs:
     *   - design_1: Walking Into the New Year (Horizon highway, silhouette walker, sweeping gold ribbon, fireworks, 18-flag garland, party-hat Spark)
     *   - design_2: Outgoing -> Incoming Egg Hatch Evolution (Wobble -> Crack -> Shatter & Shards -> Liberated Gold Year, crowned Spark, 18-flag garland, fireworks)
     *   - design_3: Midnight New Year Celebration (Monumental Year Watermark, Fireworks & Bokeh, 18-flag garland, party-hat Spark)
     */
    function bc_festive_render_new_year_layers($festival, $design, $mode, $outgoing, $incoming) {
        $headline = $festival['headline'] ?? ('Happy New Year ' . $incoming);
        $subline = $festival['subline'] ?? '';
        $out_s = (string)$outgoing;
        $in_s = (string)$incoming;

        ob_start();
        if ($design === 'design_1'):
            // DESIGN 1: Walking Into the New Year — Horizon Highway, Walker, Ribbon, Fireworks & 18-Flag Garland
            ?>
            <div class="bc-ny1-sky-backdrop" aria-hidden="true"></div>
            <?php echo bc_festive_render_ny_garland('bcny1WireGlow', 'rgba(255, 224, 130, 0.56)', 'ornament-cap--gold'); ?>

            <div class="bc-ny1-arrival-banner" data-bcny-arrival="1" aria-live="polite">
                <div class="bc-ny1-arrival-kicker">&#10022; NEW YEAR CELEBRATION · <span data-bcny-year-pair="1"><?php echo bc_festive_e($out_s . ' → ' . $in_s); ?></span> &#10022;</div>
                <div class="bc-ny1-arrival-title" data-bcny-arrival-title="1">Happy New Year <?php echo bc_festive_e($in_s); ?>!</div>
            </div>

            <?php echo bc_festive_render_ny_spark(
                'party_hat',
                'bcny1Spark',
                '<strong>Hi, I’m Spark!</strong> Walking from ' . bc_festive_e($out_s) . ' into <span class="bc-ny-gold-txt">' . bc_festive_e($in_s) . '</span>!'
            ); ?>

            <div class="bc-festive-hud bc-xmas-hud bc-ny-hud">
                <div class="bc-festive-pill bc-xmas-pill bc-ny-pill" title="<?php echo bc_festive_e($subline); ?>">
                    <span class="bc-xmas-dot bc-ny-dot" aria-hidden="true"></span>
                    <span class="bc-festive-pill-copy">
                        <strong class="bc-festive-pill-title" data-bcny-hud-title="1"><?php echo bc_festive_e($out_s . ' → ' . $in_s); ?> · Walking Into the New Year</strong>
                        <span class="bc-festive-pill-meta" data-bcny-hud-status="1">Stepping along the golden horizon…</span>
                    </span>
                    <div class="bc-xmas-actions">
                        <button type="button" class="bc-xmas-btn" data-bcny-replay="1">Replay Walk &#8635;</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-celebrate="1">Celebrate <?php echo bc_festive_e($in_s); ?> &#10022;</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-fireworks="1">Fireworks</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-cycle-wave="1">Flags: Twinkle Wave</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-toggle-mascot="1">Hide Spark</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-toggle-dim="1">Dim Glow</button>
                    </div>
                    <?php if ($mode !== 'preview'): ?>
                        <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        elseif ($design === 'design_2'):
            // DESIGN 2: Outgoing -> Incoming Egg Hatch Evolution
            ?>
            <div class="bc-xmas3-blooms bc-ny2-blooms" aria-hidden="true">
                <span class="ambient-bloom bloom-1"></span>
                <span class="ambient-bloom bloom-2"></span>
                <span class="ambient-bloom bloom-3"></span>
            </div>

            <div class="bc-ny2-watermark" data-bcny-watermark="1" aria-hidden="true"><?php echo bc_festive_e($in_s); ?></div>

            <?php echo bc_festive_render_ny_garland('bcny2WireGlow', 'rgba(255, 224, 130, 0.56)', 'ornament-cap--gold'); ?>

            <section class="bc-ny2-egg-stage phase-wobble" data-bcny-egg-stage="1" aria-label="New Year Egg Hatch Evolution">
                <?php if ($mode !== 'preview'): ?>
                    <button type="button" class="bc-xmas1-santa-close bc-ny2-egg-close" data-bcny-close-egg="1" aria-label="Hide Egg Evolution" title="Hide Egg">&#10005;</button>
                <?php endif; ?>
                <div class="bc-ny2-phase-badge" data-bcny-phase-badge="1">
                    <span class="bc-ny2-phase-dot" aria-hidden="true"></span>
                    <span data-bcny-phase-text="1"><?php echo bc_festive_e($out_s); ?> Ready to Evolve…</span>
                </div>

                <div class="bc-ny2-egg-wrapper" data-bcny-egg-trigger="1" role="button" tabindex="0" title="Click to Crack &amp; Hatch <?php echo bc_festive_e($in_s); ?>">
                    <div class="bc-ny2-halo" aria-hidden="true"></div>
                    <div class="bc-ny2-shockwave" aria-hidden="true"></div>

                    <svg class="bc-ny2-egg-svg" viewBox="0 0 280 350" aria-hidden="true">
                        <defs>
                            <radialGradient id="bcny2EggShell" cx="38%" cy="32%" r="72%">
                                <stop offset="0%" stop-color="#f3e8ff"/>
                                <stop offset="32%" stop-color="#c4b5fd"/>
                                <stop offset="68%" stop-color="#6d4aff"/>
                                <stop offset="100%" stop-color="#22106e"/>
                            </radialGradient>
                            <linearGradient id="bcny2EggGold" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#fffbeb"/>
                                <stop offset="35%" stop-color="#fde047"/>
                                <stop offset="70%" stop-color="#d97706"/>
                                <stop offset="100%" stop-color="#fef08a"/>
                            </linearGradient>
                            <filter id="bcny2CrackGlow" x="-30%" y="-30%" width="160%" height="160%">
                                <feGaussianBlur stdDeviation="4" result="blur"/>
                                <feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge>
                            </filter>
                            <clipPath id="bcny2TopClip">
                                <polygon points="0,0 280,0 280,175 245,164 210,188 175,162 140,192 105,164 70,186 35,165 0,175"/>
                            </clipPath>
                            <clipPath id="bcny2BotClip">
                                <polygon points="0,350 280,350 280,175 245,164 210,188 175,162 140,192 105,164 70,186 35,165 0,175"/>
                            </clipPath>
                        </defs>

                        <ellipse class="bc-ny2-egg-shadow" cx="140" cy="332" rx="76" ry="11" fill="rgba(10, 5, 42, 0.58)"/>

                        <g class="bc-ny2-egg-top" clip-path="url(#bcny2TopClip)">
                            <path d="M 140 22 C 208 22, 248 122, 248 202 C 248 278, 200 322, 140 322 C 80 322, 32 278, 32 202 C 32 122, 72 22, 140 22 Z"
                                  fill="url(#bcny2EggShell)" stroke="rgba(255,232,163,0.55)" stroke-width="2.2"/>
                            <path d="M 60 118 Q 140 152 220 118" fill="none" stroke="url(#bcny2EggGold)" stroke-width="3.2" opacity="0.88"/>
                            <path d="M 88 74 Q 140 94 192 74" fill="none" stroke="url(#bcny2EggGold)" stroke-width="1.8" stroke-dasharray="4 6" opacity="0.72"/>
                            <text x="140" y="196" text-anchor="middle" font-family="Georgia, 'Times New Roman', serif" font-size="48" font-weight="900" letter-spacing="4" fill="url(#bcny2EggGold)" stroke="rgba(22,11,79,0.75)" stroke-width="1.4"><?php echo bc_festive_e($out_s); ?></text>
                            <ellipse cx="96" cy="96" rx="18" ry="38" transform="rotate(-18 96 96)" fill="rgba(255,255,255,0.28)"/>
                        </g>

                        <g class="bc-ny2-egg-bottom" clip-path="url(#bcny2BotClip)">
                            <path d="M 140 22 C 208 22, 248 122, 248 202 C 248 278, 200 322, 140 322 C 80 322, 32 278, 32 202 C 32 122, 72 22, 140 22 Z"
                                  fill="url(#bcny2EggShell)" stroke="rgba(255,232,163,0.55)" stroke-width="2.2"/>
                            <path d="M 48 236 Q 140 274 232 236" fill="none" stroke="url(#bcny2EggGold)" stroke-width="3.2" opacity="0.88"/>
                            <path d="M 74 278 Q 140 302 206 278" fill="none" stroke="url(#bcny2EggGold)" stroke-width="1.8" stroke-dasharray="4 6" opacity="0.72"/>
                            <text x="140" y="196" text-anchor="middle" font-family="Georgia, 'Times New Roman', serif" font-size="48" font-weight="900" letter-spacing="4" fill="url(#bcny2EggGold)" stroke="rgba(22,11,79,0.75)" stroke-width="1.4"><?php echo bc_festive_e($out_s); ?></text>
                        </g>

                        <g class="bc-ny2-egg-cracks" filter="url(#bcny2CrackGlow)">
                            <polyline points="32,175 70,186 105,164 140,192 175,162 210,188 245,164 248,175"
                                      fill="none" stroke="#fef08a" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round"/>
                            <polyline points="140,192 128,236 146,262" fill="none" stroke="#fde047" stroke-width="2.4" stroke-linecap="round"/>
                            <polyline points="140,192 158,136 142,102" fill="none" stroke="#fde047" stroke-width="2.4" stroke-linecap="round"/>
                        </g>
                    </svg>

                    <div class="bc-ny2-year-reveal" aria-live="polite">
                        <span class="bc-ny2-reveal-pill">&#10022; HAPPY NEW YEAR &#10022;</span>
                        <span class="bc-ny2-reveal-year" data-bcny-incoming-year="1"><?php echo bc_festive_e($in_s); ?></span>
                    </div>
                </div>
            </section>

            <?php echo bc_festive_render_ny_spark(
                'crown',
                'bcny2Spark',
                '<strong>Hi, I’m Spark!</strong> ' . bc_festive_e($out_s) . ' is evolving into <span class="bc-ny-gold-txt">' . bc_festive_e($in_s) . '</span>!'
            ); ?>

            <div class="bc-festive-hud bc-xmas-hud bc-ny-hud">
                <div class="bc-festive-pill bc-xmas-pill bc-ny-pill" title="<?php echo bc_festive_e($subline); ?>">
                    <span class="bc-xmas-dot bc-ny-dot" aria-hidden="true"></span>
                    <span class="bc-festive-pill-copy">
                        <strong class="bc-festive-pill-title"><?php echo bc_festive_e($out_s . ' → ' . $in_s); ?> · Egg Hatch Evolution</strong>
                        <span class="bc-festive-pill-meta" data-bcny-hud-status="1">Automated hatch &amp; rebirth loop</span>
                    </span>
                    <div class="bc-xmas-actions">
                        <button type="button" class="bc-xmas-btn" data-bcny-crack="1">Crack Open <?php echo bc_festive_e($in_s); ?> &#10022;</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-replay-hatch="1">Replay Hatch &#8635;</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-fireworks="1">Fireworks</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-cycle-wave="1">Flags: Twinkle Wave</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-toggle-egg="1">Hide Egg</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-toggle-mascot="1">Hide Spark</button>
                    </div>
                    <?php if ($mode !== 'preview'): ?>
                        <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        else:
            // DESIGN 3: Monumental New Year Watermark, Fireworks, Champagne/Platinum/Violet Bokeh, 18-Flag Garland & Spark
            ?>
            <div class="bc-xmas3-blooms bc-ny3-blooms" aria-hidden="true">
                <span class="ambient-bloom bloom-1"></span>
                <span class="ambient-bloom bloom-2"></span>
            </div>

            <div class="bc-ny3-sky-stage" aria-hidden="true">
                <div class="bc-ny3-watermark" data-bcny-sky-year="1"><?php echo bc_festive_e($in_s); ?></div>
                <div class="bc-ny3-submark" data-bcny-sky-sub="1">HAPPY NEW YEAR · <?php echo bc_festive_e($out_s . ' → ' . $in_s); ?></div>
            </div>

            <?php echo bc_festive_render_ny_garland('bcny3WireGlow', 'rgba(255, 255, 255, 0.56)', 'ornament-cap--gold'); ?>

            <?php echo bc_festive_render_ny_spark(
                'party_hat',
                'bcny3Spark',
                '<strong>Hi, I’m Spark!</strong> Cheers from ' . bc_festive_e($out_s) . ' to <span class="bc-ny-gold-txt">' . bc_festive_e($in_s) . '</span>!'
            ); ?>

            <div class="bc-festive-hud bc-xmas-hud bc-ny-hud">
                <div class="bc-festive-pill bc-xmas-pill bc-ny-pill" title="<?php echo bc_festive_e($subline); ?>">
                    <span class="bc-xmas-dot bc-ny-dot" aria-hidden="true"></span>
                    <span class="bc-festive-pill-copy">
                        <strong class="bc-festive-pill-title"><?php echo bc_festive_e($headline); ?> · <?php echo bc_festive_e($out_s . ' ↔ ' . $in_s); ?></strong>
                        <span class="bc-festive-pill-meta" data-bcny-hud-status="1">Midnight fireworks &amp; bokeh finale</span>
                    </span>
                    <div class="bc-xmas-actions">
                        <button type="button" class="bc-xmas-btn" data-bcny-fireworks="1">Launch Fireworks &#10022;</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-midnight="1">Midnight <?php echo bc_festive_e($in_s); ?></button>
                        <button type="button" class="bc-xmas-btn" data-bcny-cycle-wave="1">Flags: Twinkle Wave</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-toggle-mascot="1">Hide Spark</button>
                        <button type="button" class="bc-xmas-btn" data-bcny-toggle-dim="1">Dim</button>
                    </div>
                    <?php if ($mode !== 'preview'): ?>
                        <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        endif;
        return ob_get_clean();
    }
}

if (!function_exists('bc_festive_render_valentine_layers')) {
    /**
     * Render bespoke Valentine's Season layers for each of the 3 designs:
     * - design_1: Romantic Fairy-Light & Heart Garland + Swinging Foil Balloons + Click-Anywhere Love Sparkles
     * - design_2: Valentine Love Gift Hamper & Service Discounts (Hero Section Takeover)
     * - design_3: Live Split Vault & Shared Couple Pot + Love Gift Pack (Hero Section Takeover)
     */
    function bc_festive_render_valentine_layers($festival, $design, $mode) {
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
            $site_brand = ucfirst((string)($parts[0] ?: 'Love'));
        }
        if ($site_brand === '') {
            $site_brand = 'Love';
        }
        $brand_upper = strtoupper(preg_replace('/[^A-Za-z0-9 &]/', '', $site_brand));
        if ($brand_upper === '') {
            $brand_upper = 'VALENTINE';
        }

        // Shared SVG heart garland + swinging foil balloons helper markup for design_1 and design_2
        $render_garland = function ($uid_prefix) {
            $bulb_positions = array(
                array('x' => 70,  'y' => 54, 'color' => '#fda4af', 'delay' => '0s',    'heart' => false),
                array('x' => 165, 'y' => 70, 'color' => '#fb7185', 'delay' => '0.4s',  'heart' => true,  'tone' => 'ruby'),
                array('x' => 260, 'y' => 53, 'color' => '#fcd34d', 'delay' => '0.8s',  'heart' => false),
                array('x' => 355, 'y' => 44, 'color' => '#f43f5e', 'delay' => '1.2s',  'heart' => true,  'tone' => 'rosegold'),
                array('x' => 450, 'y' => 69, 'color' => '#fda4af', 'delay' => '0.2s',  'heart' => false),
                array('x' => 545, 'y' => 63, 'color' => '#ec4899', 'delay' => '0.6s',  'heart' => true,  'tone' => 'ruby'),
                array('x' => 640, 'y' => 42, 'color' => '#fb7185', 'delay' => '1.0s',  'heart' => false),
                array('x' => 735, 'y' => 60, 'color' => '#fcd34d', 'delay' => '1.4s',  'heart' => true,  'tone' => 'rosegold'),
                array('x' => 830, 'y' => 68, 'color' => '#f43f5e', 'delay' => '0.3s',  'heart' => false),
                array('x' => 925, 'y' => 46, 'color' => '#fda4af', 'delay' => '0.7s',  'heart' => true,  'tone' => 'ruby'),
                array('x' => 1020,'y' => 52, 'color' => '#fb7185', 'delay' => '1.1s',  'heart' => false),
                array('x' => 1115,'y' => 70, 'color' => '#ec4899', 'delay' => '1.5s',  'heart' => true,  'tone' => 'rosegold'),
                array('x' => 1210,'y' => 52, 'color' => '#fcd34d', 'delay' => '0.5s',  'heart' => false),
                array('x' => 1305,'y' => 44, 'color' => '#fda4af', 'delay' => '0.9s',  'heart' => true,  'tone' => 'ruby'),
                array('x' => 1390,'y' => 62, 'color' => '#fb7185', 'delay' => '1.3s',  'heart' => false),
            );
            ob_start();
            ?>
            <div class="bc-val-garland" aria-hidden="true">
                <svg class="bc-val-garland-svg" viewBox="0 0 1440 120" preserveAspectRatio="none">
                    <defs>
                        <filter id="<?php echo $uid_prefix; ?>Glow" x="-40%" y="-40%" width="180%" height="180%">
                            <feGaussianBlur stdDeviation="3.5" result="blur"/>
                            <feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge>
                        </filter>
                        <linearGradient id="<?php echo $uid_prefix; ?>Ruby" x1="0%" y1="0%" x2="100%" y2="100%">
                            <stop offset="0%" stop-color="#fda4af"/>
                            <stop offset="45%" stop-color="#e11d48"/>
                            <stop offset="100%" stop-color="#881337"/>
                        </linearGradient>
                        <linearGradient id="<?php echo $uid_prefix; ?>Rose" x1="0%" y1="0%" x2="100%" y2="100%">
                            <stop offset="0%" stop-color="#fef3c7"/>
                            <stop offset="45%" stop-color="#fda4af"/>
                            <stop offset="100%" stop-color="#be123c"/>
                        </linearGradient>
                    </defs>
                    <path d="M-20,6 Q180,88 360,26 T720,44 T1080,26 T1460,52" fill="none" stroke="rgba(253,164,175,0.42)" stroke-width="2"/>
                    <path d="M-20,16 Q160,64 380,46 T760,66 T1140,42 T1460,62" fill="none" stroke="rgba(252,211,77,0.3)" stroke-width="1.5"/>
                    <?php foreach ($bulb_positions as $idx => $bp): ?>
                        <g transform="translate(<?php echo $bp['x']; ?>, <?php echo $bp['y']; ?>)">
                            <circle class="bc-val-fairy-bulb" cx="0" cy="0" r="4.5" fill="<?php echo $bp['color']; ?>" filter="url(#<?php echo $uid_prefix; ?>Glow)" style="animation-delay:<?php echo $bp['delay']; ?>"/>
                            <circle cx="0" cy="0" r="1.8" fill="#ffffff" opacity="0.9"/>
                            <?php if (!empty($bp['heart'])): ?>
                                <g class="bc-val-garland-charm" style="animation-delay:<?php echo $bp['delay']; ?>">
                                    <line x1="0" y1="3" x2="0" y2="16" stroke="rgba(255,228,230,0.48)" stroke-width="1.2"/>
                                    <path d="M0,16 C-4,12 -11,14 -11,20 C-11,26 -3,31 0,34 C3,31 11,26 11,20 C11,14 4,12 0,16 Z"
                                          fill="url(#<?php echo $uid_prefix . ($bp['tone'] === 'ruby' ? 'Ruby' : 'Rose'); ?>)"
                                          stroke="rgba(255,255,255,0.45)" stroke-width="0.9"
                                          filter="url(#<?php echo $uid_prefix; ?>Glow)"/>
                                    <ellipse cx="-3.5" cy="18" rx="2.2" ry="1.2" fill="rgba(255,255,255,0.55)" transform="rotate(-25 -3.5 18)"/>
                                </g>
                            <?php endif; ?>
                        </g>
                    <?php endforeach; ?>
                </svg>
            </div>
            <?php
            return ob_get_clean();
        };

        $render_balloons = function ($uid_prefix, $include_extra = true) {
            ob_start();
            ?>
            <div class="bc-val-balloons-layer" aria-hidden="true">
                <div class="bc-val-balloon-wrap bc-val-balloon--hero-left" data-bc-val-balloon="1">
                    <svg class="bc-val-balloon-svg" viewBox="0 0 180 280" fill="none">
                        <defs>
                            <radialGradient id="<?php echo $uid_prefix; ?>FoilMain" cx="32%" cy="28%" r="70%">
                                <stop offset="0%" stop-color="#fff1f2"/>
                                <stop offset="22%" stop-color="#fb7185"/>
                                <stop offset="65%" stop-color="#e11d48"/>
                                <stop offset="100%" stop-color="#881337"/>
                            </radialGradient>
                        </defs>
                        <path d="M90,152 Q84,188 94,220 T88,274" stroke="rgba(253,164,175,0.7)" stroke-width="2" stroke-linecap="round"/>
                        <path d="M90,148 L84,158 L96,158 Z" fill="#be123c"/>
                        <path d="M90,46 C62,14 14,24 14,68 C14,108 58,136 90,152 C122,136 166,108 166,68 C166,24 118,14 90,46 Z"
                              fill="url(#<?php echo $uid_prefix; ?>FoilMain)" stroke="rgba(255,228,230,0.45)" stroke-width="2"/>
                        <ellipse cx="52" cy="56" rx="16" ry="9" transform="rotate(-28 52 56)" fill="rgba(255,255,255,0.42)"/>
                        <circle cx="44" cy="70" r="4" fill="rgba(255,255,255,0.34)"/>
                    </svg>
                </div>

                <div class="bc-val-balloon-wrap bc-val-balloon--hero-right" data-bc-val-balloon="1">
                    <svg class="bc-val-balloon-svg" viewBox="0 0 180 280" fill="none">
                        <defs>
                            <radialGradient id="<?php echo $uid_prefix; ?>FoilPink" cx="34%" cy="28%" r="72%">
                                <stop offset="0%" stop-color="#fff5f7"/>
                                <stop offset="25%" stop-color="#f9a8d4"/>
                                <stop offset="65%" stop-color="#ec4899"/>
                                <stop offset="100%" stop-color="#831843"/>
                            </radialGradient>
                        </defs>
                        <path d="M90,152 Q96,190 86,224 T94,274" stroke="rgba(252,211,77,0.6)" stroke-width="2" stroke-linecap="round"/>
                        <path d="M90,148 L84,158 L96,158 Z" fill="#9d174d"/>
                        <path d="M90,46 C62,14 14,24 14,68 C14,108 58,136 90,152 C122,136 166,108 166,68 C166,24 118,14 90,46 Z"
                              fill="url(#<?php echo $uid_prefix; ?>FoilPink)" stroke="rgba(255,255,255,0.45)" stroke-width="2"/>
                        <ellipse cx="54" cy="56" rx="14" ry="8" transform="rotate(-26 54 56)" fill="rgba(255,255,255,0.4)"/>
                    </svg>
                </div>

                <?php if ($include_extra): ?>
                    <div class="bc-val-balloon-wrap bc-val-balloon--sub-left" data-bc-val-balloon="1">
                        <svg class="bc-val-balloon-svg" viewBox="0 0 120 190" fill="none">
                            <defs>
                                <radialGradient id="<?php echo $uid_prefix; ?>FoilGold" cx="35%" cy="28%" r="70%">
                                    <stop offset="0%" stop-color="#fef3c7"/>
                                    <stop offset="35%" stop-color="#fda4af"/>
                                    <stop offset="100%" stop-color="#be123c"/>
                                </radialGradient>
                            </defs>
                            <path d="M60,104 Q55,134 62,162 T58,188" stroke="rgba(253,164,175,0.65)" stroke-width="1.6"/>
                            <path d="M60,32 C42,10 10,16 10,46 C10,74 38,94 60,105 C82,94 110,74 110,46 C110,16 78,10 60,32 Z"
                                  fill="url(#<?php echo $uid_prefix; ?>FoilGold)" stroke="rgba(255,255,255,0.4)" stroke-width="1.5"/>
                            <ellipse cx="36" cy="40" rx="10" ry="5" transform="rotate(-28 36 40)" fill="rgba(255,255,255,0.45)"/>
                        </svg>
                    </div>
                    <div class="bc-val-balloon-wrap bc-val-balloon--sub-right" data-bc-val-balloon="1">
                        <svg class="bc-val-balloon-svg" viewBox="0 0 120 190" fill="none">
                            <path d="M60,104 Q66,134 58,162 T64,188" stroke="rgba(252,211,77,0.55)" stroke-width="1.6"/>
                            <path d="M60,32 C42,10 10,16 10,46 C10,74 38,94 60,105 C82,94 110,74 110,46 C110,16 78,10 60,32 Z"
                                  fill="url(#<?php echo $uid_prefix; ?>FoilMain)" stroke="rgba(255,255,255,0.4)" stroke-width="1.5"/>
                            <ellipse cx="36" cy="40" rx="10" ry="5" transform="rotate(-28 36 40)" fill="rgba(255,255,255,0.45)"/>
                        </svg>
                    </div>
                <?php endif; ?>
            </div>
            <?php
            return ob_get_clean();
        };

        ob_start();
        if ($design === 'design_1'):
            // DESIGN 1: Romantic Cinematic Overlay + Click-Anywhere / Any-Button Love Sparkles
            echo $render_garland('bcval1');
            echo $render_balloons('bcval1', true);
            ?>
            <div class="bc-val-ambient-glow" aria-hidden="true"></div>
            <?php if ($mode !== 'preview'): ?>
                <div class="bc-val-hud" role="toolbar" aria-label="Valentine Love Sparkles Controls">
                    <button type="button" class="bc-val-hud-btn" data-bc-val-action="glow">
                        <span class="bc-val-hud-dot" aria-hidden="true"></span>
                        <span>Glow: <strong data-bc-val-glow-label="1">Gentle Pulse</strong></span>
                    </button>
                    <button type="button" class="bc-val-hud-btn" data-bc-val-action="release">
                        <span>Release Balloons</span>
                    </button>
                    <button type="button" class="bc-val-hud-btn" data-bc-val-action="dim" data-bc-val-dim-label="1">Dim</button>
                    <button type="button" class="bc-val-hud-btn" data-bc-val-action="gust">Love Gust</button>
                    <span class="bc-val-hud-tip">Tap anywhere or any button for love sparkles</span>
                    <button type="button" class="bc-festive-close bc-val-hud-close" aria-label="Hide Valentine celebration" data-bc-festive-close="1">&times;</button>
                </div>
            <?php else: ?>
                <div class="bc-val-preview-pill">
                    <span>♥ Click anywhere or any button to burst love sparkles</span>
                </div>
            <?php endif; ?>
            <?php
        elseif ($design === 'design_2'):
            // DESIGN 2: Valentine Love Gift Hamper & Service Discounts (Hero Section Takeover)
            $hamper_tiers = array(
                'starter' => array(
                    'label' => 'Sweetheart',
                    'badge' => '-20%',
                    'badgeTone' => 'rose',
                    'name' => 'Sweetheart Love Starter Pack',
                    'price' => '₦12,000',
                    'was' => '₦15,000',
                    'save' => 'Save ₦3,000',
                    'pct' => '20%',
                    'items' => array(
                        array('icon' => '📶', 'title' => '10GB Data + ₦2,500 Airtime', 'sub' => 'Instant delivery to all Nigerian networks', 'price' => '₦6,000', 'was' => '₦7,500', 'off' => '-20%'),
                        array('icon' => '🎬', 'title' => 'Spotify Duo + Showmax Mobile', 'sub' => '1-month romance streaming voucher', 'price' => '₦3,200', 'was' => '₦4,000', 'off' => '-20%'),
                        array('icon' => '💌', 'title' => 'Digital Love Note + ₦500 Cashback', 'sub' => 'Custom greeting card & instant credit', 'price' => '₦2,800', 'was' => '₦3,500', 'off' => '-20%'),
                    ),
                    'peeks' => array(
                        array('tag' => 'Streaming', 'off' => '-20%', 'title' => 'Spotify + Showmax', 'sub' => 'Romance Pass', 'tone' => 'dark'),
                        array('tag' => '⚡ Instant Data', 'off' => '-20%', 'title' => '10GB + Airtime', 'sub' => 'All Networks', 'tone' => 'indigo'),
                        array('tag' => 'Love Card', 'off' => '-20%', 'title' => '₦500 Cashback', 'sub' => 'Instant Gift', 'tone' => 'rose'),
                    ),
                ),
                'luxury' => array(
                    'label' => 'Cupid’s Luxury',
                    'badge' => '-30%',
                    'badgeTone' => 'gold',
                    'name' => 'Cupid’s Luxury Love Hamper',
                    'price' => '₦24,500',
                    'was' => '₦35,000',
                    'save' => 'Save ₦10,500',
                    'pct' => '30%',
                    'items' => array(
                        array('icon' => '📶', 'title' => '25GB Data + ₦5,000 Instant Airtime', 'sub' => 'MTN, Airtel, Glo & 9mobile instant top-up', 'price' => '₦8,400', 'was' => '₦12,000', 'off' => '-30%'),
                        array('icon' => '🎬', 'title' => 'Netflix & Spotify Premium Duo Pass', 'sub' => '1-Month digital voucher code unlocked', 'price' => '₦6,750', 'was' => '₦9,000', 'off' => '-25%'),
                        array('icon' => '🎁', 'title' => '$15 Apple / Amazon Voucher + ₦1,500 Cashback', 'sub' => 'Redeemable globally + bonus wallet credit', 'price' => '₦9,350', 'was' => '₦14,000', 'off' => '-33%'),
                    ),
                    'peeks' => array(
                        array('tag' => 'Streaming', 'off' => '-25%', 'title' => 'Netflix & Spotify', 'sub' => '1-Month Duo Pass', 'tone' => 'dark'),
                        array('tag' => '⚡ Instant Data', 'off' => '-30%', 'title' => '25GB + Airtime', 'sub' => 'All NG Networks', 'tone' => 'indigo'),
                        array('tag' => 'Gift Card', 'off' => '-33%', 'title' => '$15 Global Voucher', 'sub' => 'Apple / Amazon', 'tone' => 'rose'),
                    ),
                ),
                'datenight' => array(
                    'label' => 'Date Night',
                    'badge' => '-25%',
                    'badgeTone' => 'pink',
                    'name' => 'Date Night & Dining Love Pack',
                    'price' => '₦18,750',
                    'was' => '₦25,000',
                    'save' => 'Save ₦6,250',
                    'pct' => '25%',
                    'items' => array(
                        array('icon' => '🍽️', 'title' => 'Uber / Chowdeck Date Voucher', 'sub' => 'Instant digital dining & ride credit', 'price' => '₦9,000', 'was' => '₦12,000', 'off' => '-25%'),
                        array('icon' => '💡', 'title' => 'Cable TV Bouquet + Zero-Fee Power', 'sub' => 'DStv/GOtv romance weekend + electricity token', 'price' => '₦5,250', 'was' => '₦7,000', 'off' => '-25%'),
                        array('icon' => '📶', 'title' => '15GB Weekend Data + Love Note', 'sub' => 'High-speed bundle with custom e-card', 'price' => '₦4,500', 'was' => '₦6,000', 'off' => '-25%'),
                    ),
                    'peeks' => array(
                        array('tag' => 'Date Night', 'off' => '-25%', 'title' => 'Dining & Rides', 'sub' => 'Instant Voucher', 'tone' => 'dark'),
                        array('tag' => '⚡ Cable + Data', 'off' => '-25%', 'title' => '15GB + Bouquet', 'sub' => 'Zero Convenience Fee', 'tone' => 'indigo'),
                        array('tag' => 'Love Card', 'off' => '-25%', 'title' => 'Digital Keepsake', 'sub' => 'Custom Message', 'tone' => 'rose'),
                    ),
                ),
            );
            $default_tier = $hamper_tiers['luxury'];
            echo $render_garland('bcval2');
            echo $render_balloons('bcval2', false);
            ?>
            <div class="bc-val-ambient-glow" aria-hidden="true"></div>
            <div class="bc-val2-shell" data-bc-val2-tiers="<?php echo bc_festive_e(json_encode($hamper_tiers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>">
                <div class="bc-val2-hero-grid">
                    <!-- LEFT COLUMN: Love Gift Pack Bundle Selector & Service Discounts -->
                    <div class="bc-val2-card bc-val2-card--left">
                        <div class="bc-val2-card-head">
                            <span class="bc-val2-badge">💝 Valentine Love Hampers</span>
                            <span class="bc-val2-pill-off">UP TO 30% OFF BUNDLES</span>
                        </div>
                        <h1 class="bc-val2-title">Send a curated <span>Love Gift Pack</span>, priced in naira.</h1>
                        <p class="bc-val2-sub">Bundle discounted Airtime, Data, Streaming, Electricity &amp; Global Gift Cards into one unwrap-ready hamper.</p>

                        <div class="bc-val2-tier-tabs" role="tablist" aria-label="Love Gift Pack Tiers">
                            <?php foreach ($hamper_tiers as $tk => $tv): ?>
                                <button type="button"
                                        class="bc-val2-tier-btn<?php echo $tk === 'luxury' ? ' is-active' : ''; ?>"
                                        data-bc-val2-tier="<?php echo bc_festive_e($tk); ?>"
                                        role="tab"
                                        aria-selected="<?php echo $tk === 'luxury' ? 'true' : 'false'; ?>">
                                    <span class="bc-val2-tier-top">
                                        <strong><?php echo bc_festive_e($tv['label']); ?></strong>
                                        <span class="bc-val2-tier-off bc-val2-tier-off--<?php echo bc_festive_e($tv['badgeTone']); ?>"><?php echo bc_festive_e($tv['badge']); ?></span>
                                    </span>
                                    <span class="bc-val2-tier-price"><?php echo bc_festive_e($tv['price']); ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>

                        <div class="bc-val2-items" data-bc-val2-items="1">
                            <?php foreach ($default_tier['items'] as $it): ?>
                                <div class="bc-val2-item">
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
                                <div class="bc-val2-foot-label">Bundle Total (<span data-bc-val2-save="1"><?php echo bc_festive_e($default_tier['save']); ?></span>)</div>
                                <div class="bc-val2-foot-price">
                                    <strong data-bc-val2-price="1"><?php echo bc_festive_e($default_tier['price']); ?></strong>
                                    <del data-bc-val2-was="1"><?php echo bc_festive_e($default_tier['was']); ?></del>
                                </div>
                            </div>
                            <div class="bc-val2-actions">
                                <button type="button" class="bc-val2-btn-ghost" data-bc-val2-open-modal="customize">Customize</button>
                                <button type="button" class="bc-val2-btn-cta" data-bc-val2-open-modal="claim">
                                    Claim <span data-bc-val2-pct="1"><?php echo bc_festive_e($default_tier['pct']); ?></span> Discount &rarr;
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- RIGHT COLUMN: Interactive 3D Velvet & Gold Love Gift Hamper -->
                    <div class="bc-val2-card bc-val2-card--right">
                        <div class="bc-val2-card-head">
                            <div>
                                <div class="bc-val2-eyebrow-pink">Interactive Love Gift Hamper</div>
                                <h2 class="bc-val2-pack-title" data-bc-val2-packname="1"><?php echo bc_festive_e($default_tier['name']); ?></h2>
                            </div>
                            <span class="bc-val2-instant-pill">Instant Naira Pack</span>
                        </div>

                        <div class="bc-val2-hamper-stage">
                            <div class="bc-val2-hamper-aura" aria-hidden="true"></div>
                            <div class="bc-val2-starburst" aria-hidden="true">
                                <span>SAVE</span>
                                <strong data-bc-val2-pct-badge="1"><?php echo bc_festive_e($default_tier['pct']); ?></strong>
                                <span>OFF</span>
                            </div>

                            <!-- Peeking Service Voucher Cards -->
                            <div class="bc-val2-peeks" data-bc-val2-peeks="1">
                                <?php foreach ($default_tier['peeks'] as $pk_idx => $pk): ?>
                                    <div class="bc-val2-peek bc-val2-peek--<?php echo $pk_idx + 1; ?> bc-val2-peek-tone--<?php echo bc_festive_e($pk['tone']); ?>">
                                        <div class="bc-val2-peek-top">
                                            <span><?php echo bc_festive_e($pk['tag']); ?></span>
                                            <em><?php echo bc_festive_e($pk['off']); ?></em>
                                        </div>
                                        <strong><?php echo bc_festive_e($pk['title']); ?></strong>
                                        <small><?php echo bc_festive_e($pk['sub']); ?></small>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <!-- 3D Velvet & Gold-Trimmed Hamper Basket -->
                            <div class="bc-val2-basket">
                                <div class="bc-val2-basket-rim"></div>
                                <div class="bc-val2-basket-ribbon-v"></div>
                                <div class="bc-val2-basket-ribbon-h"></div>
                                <div class="bc-val2-basket-bow" aria-hidden="true">
                                    <span></span><span></span><i>♥</i>
                                </div>
                                <div class="bc-val2-hangtag">
                                    <?php echo bc_festive_e($brand_upper); ?> LOVE HAMPER &hearts;
                                </div>
                            </div>
                        </div>

                        <div class="bc-val2-guarantees">
                            <div><strong>100% Digital</strong><span>Delivered in Seconds</span></div>
                            <div><strong>Naira Pricing</strong><span>Zero FX Hidden Fees</span></div>
                            <div><strong>Love Card</strong><span>Custom Message</span></div>
                        </div>
                    </div>
                </div>

                <!-- Discounted Services Showcase Bar inside Hero Takeover -->
                <div class="bc-val2-services-bar">
                    <a href="/BillsAndAirtime.php" class="bc-val2-svc-chip">
                        <span class="bc-val2-svc-tag">UP TO 30% OFF</span>
                        <strong>Airtime &amp; Data Love Packs</strong>
                        <span>MTN, Airtel, Glo, 9mobile</span>
                    </a>
                    <a href="/services/gift-cards.php" class="bc-val2-svc-chip">
                        <span class="bc-val2-svc-tag">20% OFF FX FEE</span>
                        <strong>Global Gift Cards</strong>
                        <span>Apple, Amazon, Steam, Netflix</span>
                    </a>
                    <a href="/BillsAndAirtime.php" class="bc-val2-svc-chip">
                        <span class="bc-val2-svc-tag">ZERO SERVICE FEE</span>
                        <strong>Power &amp; Cable Bouquets</strong>
                        <span>DStv, GOtv, PHCN, Startimes</span>
                    </a>
                    <a href="/web/Dashboard.php" class="bc-val2-svc-chip">
                        <span class="bc-val2-svc-tag">FREE ISSUE</span>
                        <strong>Valentine Virtual Cards</strong>
                        <span>Instant USD &amp; Naira Spend</span>
                    </a>
                </div>

                <?php if ($mode !== 'preview'): ?>
                    <div class="bc-val-hud" role="toolbar" aria-label="Valentine Love Hamper Controls">
                        <button type="button" class="bc-val-hud-btn" data-bc-val-action="glow">
                            <span class="bc-val-hud-dot" aria-hidden="true"></span>
                            <span>Glow: <strong data-bc-val-glow-label="1">Gentle Pulse</strong></span>
                        </button>
                        <button type="button" class="bc-val-hud-btn" data-bc-val-action="release">Release Balloons</button>
                        <button type="button" class="bc-val-hud-btn" data-bc-val-action="dim" data-bc-val-dim-label="1">Dim</button>
                        <button type="button" class="bc-val-hud-btn" data-bc-val-action="gust">Love Gust</button>
                        <button type="button" class="bc-festive-close bc-val-hud-close" aria-label="Restore default hero" data-bc-festive-close="1">&times;</button>
                    </div>
                <?php endif; ?>

                <!-- Interactive Send / Customize Love Hamper Modal -->
                <div class="bc-val2-modal" data-bc-val2-modal="1" hidden>
                    <div class="bc-val2-modal-backdrop" data-bc-val2-close-modal="1"></div>
                    <div class="bc-val2-modal-card" role="dialog" aria-modal="true" aria-labelledby="bcVal2ModalTitle">
                        <button type="button" class="bc-val2-modal-x" data-bc-val2-close-modal="1" aria-label="Close modal">&times;</button>
                        <span class="bc-val2-badge">💝 Love Hamper Gift Pack</span>
                        <h3 id="bcVal2ModalTitle" data-bc-val2-modal-title="1">Claim Cupid’s Luxury Love Hamper</h3>
                        <p class="bc-val2-modal-sub">Lock in <strong data-bc-val2-modal-pct="1">30% OFF</strong> and send this digital Love Gift Pack straight to someone special.</p>
                        <div class="bc-val2-modal-field">
                            <label>Recipient Phone or Email</label>
                            <input type="text" placeholder="e.g. 0803 123 4567 or lover@email.com" data-bc-val2-recipient="1">
                        </div>
                        <div class="bc-val2-modal-field">
                            <label>Love Note</label>
                            <textarea rows="2" placeholder="Happy Valentine’s Day! Enjoy data, streaming & a little treat on me ♥"></textarea>
                        </div>
                        <div class="bc-val2-modal-actions">
                            <a href="/BillsAndAirtime.php" class="bc-val2-btn-cta">Continue to Instant Checkout &rarr;</a>
                        </div>
                    </div>
                </div>
            </div>
            <?php
        else:
            // DESIGN 3: Live Split Vault & Shared Couple Pot + Love Gift Pack (Hero Section Takeover)
            ?>
            <div class="bc-val-ambient-glow bc-val-ambient-glow--violet" aria-hidden="true"></div>
            <div class="bc-val3-shell">
                <div class="bc-val3-hero-grid">
                    <!-- LEFT COLUMN: Love Gift Pack + Shared Couple Pot Builder -->
                    <div class="bc-val3-card bc-val3-card--left">
                        <div class="bc-val3-head-row">
                            <span class="bc-val3-live-pill"><i aria-hidden="true"></i> LIVE SPLIT VAULT &bull; COUPLE POT</span>
                            <span class="bc-val3-season-tag">&hearts; Valentine &amp; Celebration Ready</span>
                        </div>
                        <h1 class="bc-val3-title">Pool funds together, unlock <span>instant bonus perks.</span></h1>

                        <!-- FIRST FEATURE CARD: Valentine Love Gift Pack with Global Transfer 50% OFF -->
                        <div class="bc-val3-giftpack">
                            <div class="bc-val3-giftpack-top">
                                <span class="bc-val3-gp-badge">🎁 Valentine Love Gift Pack &bull; Included with Pot</span>
                                <span class="bc-val3-gp-discount">🌍 Global Transfer 50% OFF</span>
                            </div>
                            <div class="bc-val3-giftpack-body">
                                <div class="bc-val3-gp-art" aria-hidden="true">
                                    <svg viewBox="0 0 112 88" fill="none">
                                        <rect x="14" y="34" width="60" height="44" rx="8" fill="#1e1b4b" stroke="#fb7185" stroke-width="1.6"/>
                                        <rect x="10" y="25" width="68" height="14" rx="5" fill="#4c1d95" stroke="#f43f5e" stroke-width="1.5"/>
                                        <rect x="40" y="25" width="8" height="53" fill="#fb7185"/>
                                        <path d="M44,25 C34,10 18,14 22,25 Z" fill="#f43f5e"/>
                                        <path d="M44,25 C54,10 70,14 66,25 Z" fill="#fb7185"/>
                                        <g transform="rotate(8 86 38)">
                                            <rect x="54" y="12" width="52" height="32" rx="7" fill="#be185d" stroke="#fde68a" stroke-width="1.4"/>
                                            <text x="80" y="25" text-anchor="middle" fill="#fef08a" font-size="6.5" font-weight="800">FX TRANSFER</text>
                                            <text x="80" y="36" text-anchor="middle" fill="#ffffff" font-size="8.5" font-weight="900">-50% OFF</text>
                                        </g>
                                    </svg>
                                </div>
                                <div class="bc-val3-gp-copy">
                                    <strong>Love Gift Pack &amp; Discounted Services</strong>
                                    <p>Every shared pot unlocks a curated pack with <em>50% off Global Transfers</em>, discounted Data + Airtime &amp; Digital Gift Cards.</p>
                                    <div class="bc-val3-gp-chips">
                                        <span>🌍 Global FX -50%</span>
                                        <span>📶 Data + Airtime -25%</span>
                                        <span>🎟️ Gift &amp; Love Card</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Interactive Naira Contribution Presets & Slider -->
                        <div class="bc-val3-builder">
                            <div class="bc-val3-builder-head">
                                <span>Your Contribution</span>
                                <strong data-bc-val3-user-amt="1">₦50,000</strong>
                            </div>
                            <div class="bc-val3-presets">
                                <button type="button" class="bc-val3-preset" data-bc-val3-preset="10000">₦10,000</button>
                                <button type="button" class="bc-val3-preset" data-bc-val3-preset="25000">₦25,000</button>
                                <button type="button" class="bc-val3-preset is-active" data-bc-val3-preset="50000">₦50,000</button>
                                <button type="button" class="bc-val3-preset" data-bc-val3-preset="100000">₦100,000</button>
                            </div>
                            <input type="range" class="bc-val3-slider" min="5000" max="250000" step="2500" value="50000" data-bc-val3-slider="1" aria-label="Contribution amount in Naira">

                            <div class="bc-val3-modes">
                                <button type="button" class="bc-val3-mode is-active" data-bc-val3-mode="50_50">50/50 Equal Split</button>
                                <button type="button" class="bc-val3-mode" data-bc-val3-mode="70_30">70/30 Custom Split</button>
                                <button type="button" class="bc-val3-mode" data-bc-val3-mode="surprise">Surprise Top-Up</button>
                            </div>
                        </div>

                        <div class="bc-val3-ctas">
                            <button type="button" class="bc-val3-btn-primary" data-bc-val3-open-modal="1">Create Shared Pot +</button>
                            <button type="button" class="bc-val3-btn-ghost" data-bc-val3-switch="cards">Preview Dual Card</button>
                        </div>
                    </div>

                    <!-- RIGHT COLUMN: Live Split Vault & Virtual Couple Cards -->
                    <div class="bc-val3-card bc-val3-card--right">
                        <div class="bc-val3-vault-head">
                            <div>
                                <span class="bc-val3-vault-label">Live Shared Pot</span>
                                <h2 class="bc-val3-vault-title">Paris &amp; Date Night Vault</h2>
                            </div>
                            <div class="bc-val3-tabs">
                                <button type="button" class="bc-val3-tab is-active" data-bc-val3-switch="pot">Shared Pot</button>
                                <button type="button" class="bc-val3-tab" data-bc-val3-switch="cards">Virtual Cards</button>
                            </div>
                        </div>

                        <!-- Live Funding Goal Meter -->
                        <div class="bc-val3-meter-box">
                            <div class="bc-val3-meter-nums">
                                <div>
                                    <span>Pooled + Auto Match</span>
                                    <strong data-bc-val3-total="1">₦105,000</strong>
                                </div>
                                <div class="bc-val3-meter-right">
                                    <span>Goal Target</span>
                                    <strong data-bc-val3-goal="1">₦120,000 (88%)</strong>
                                </div>
                            </div>
                            <div class="bc-val3-bar-track">
                                <div class="bc-val3-bar-fill" data-bc-val3-bar="1" style="width:88%"></div>
                            </div>
                            <div class="bc-val3-match-note">
                                <span data-bc-val3-match-label="1">+₦5,000 Auto-Match (+5%)</span>
                                <span>50% FX Fee Off Active</span>
                            </div>
                        </div>

                        <!-- Panel 1: Shared Pot Live Split -->
                        <div class="bc-val3-panel" data-bc-val3-panel="pot">
                            <div class="bc-val3-partners">
                                <div class="bc-val3-partner">
                                    <div class="bc-val3-avatar">YOU</div>
                                    <div>
                                        <strong>Your Share</strong>
                                        <span data-bc-val3-host-share="1">₦50,000 (50%)</span>
                                    </div>
                                </div>
                                <div class="bc-val3-partner">
                                    <div class="bc-val3-avatar bc-val3-avatar--rose">&hearts;</div>
                                    <div>
                                        <strong>Partner Share</strong>
                                        <span data-bc-val3-partner-share="1">₦50,000 (50%)</span>
                                    </div>
                                </div>
                            </div>

                            <div class="bc-val3-perks-grid">
                                <div class="bc-val3-perk">
                                    <span>Auto-Match</span>
                                    <strong data-bc-val3-perk-match="1">+₦5,000</strong>
                                </div>
                                <div class="bc-val3-perk">
                                    <span>Service Pack</span>
                                    <strong>Up to 50% OFF</strong>
                                </div>
                                <div class="bc-val3-perk">
                                    <span>Transfers</span>
                                    <strong>Zero Local Fee</strong>
                                </div>
                            </div>
                        </div>

                        <!-- Panel 2: Dual Virtual Couple Cards -->
                        <div class="bc-val3-panel" data-bc-val3-panel="cards" hidden>
                            <div class="bc-val3-dual-cards">
                                <div class="bc-val3-vcard bc-val3-vcard--host">
                                    <div class="bc-val3-vcard-top">
                                        <span><?php echo bc_festive_e($brand_upper); ?> SPLIT</span>
                                        <em>Card 1/2</em>
                                    </div>
                                    <div class="bc-val3-vcard-num">•••• &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; 4829</div>
                                    <div class="bc-val3-vcard-foot">
                                        <span>Host Share</span>
                                        <strong data-bc-val3-card1-rule="1">50% Split Limit</strong>
                                    </div>
                                </div>
                                <div class="bc-val3-vcard bc-val3-vcard--partner">
                                    <div class="bc-val3-vcard-top">
                                        <span>COUPLE LOVE PASS</span>
                                        <em>Card 2/2</em>
                                    </div>
                                    <div class="bc-val3-vcard-num">•••• &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; 9014</div>
                                    <div class="bc-val3-vcard-foot">
                                        <span>Partner Share</span>
                                        <strong data-bc-val3-card2-rule="1">50% Split Limit</strong>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="bc-val3-sim-row">
                            <button type="button" class="bc-val3-sim-btn" data-bc-val3-topup="1">&#9889; Simulate +₦5,000 Top-Up</button>
                            <a href="/web/Dashboard.php" class="bc-val3-link">Open Wallet &rarr;</a>
                            <?php if ($mode !== 'preview'): ?>
                                <button type="button" class="bc-festive-close bc-val3-close" aria-label="Restore default hero" data-bc-festive-close="1">&times;</button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Create Shared Split Vault Modal -->
                <div class="bc-val2-modal" data-bc-val3-modal="1" hidden>
                    <div class="bc-val2-modal-backdrop" data-bc-val3-close-modal="1"></div>
                    <div class="bc-val2-modal-card" role="dialog" aria-modal="true" aria-labelledby="bcVal3ModalTitle">
                        <button type="button" class="bc-val2-modal-x" data-bc-val3-close-modal="1" aria-label="Close modal">&times;</button>
                        <span class="bc-val3-live-pill"><i aria-hidden="true"></i> LIVE SPLIT VAULT</span>
                        <h3 id="bcVal3ModalTitle">Create Shared Couple Pot</h3>
                        <p class="bc-val2-modal-sub">Lock in your <strong data-bc-val3-modal-total="1">₦105,000</strong> pooled vault &amp; unlock the Valentine Love Gift Pack (50% off Global Transfers).</p>
                        <div class="bc-val2-modal-field">
                            <label>Pot Name</label>
                            <input type="text" value="Valentine Love &amp; Date Night Pot">
                        </div>
                        <div class="bc-val2-modal-field">
                            <label>Partner Email or Handle</label>
                            <input type="text" placeholder="partner@email.com">
                        </div>
                        <div class="bc-val2-modal-actions">
                            <a href="/web/Dashboard.php" class="bc-val3-btn-primary">Launch Shared Vault in Dashboard &rarr;</a>
                        </div>
                    </div>
                </div>
            </div>
            <?php
        endif;
        return ob_get_clean();
    }
}

if (!function_exists('bc_festive_render_stage_markup')) {
    /**
     * Render the cinematic live-action stage markup for a given festival & design.
     */
    function bc_festive_render_stage_markup($festival, $design, $mode = 'overlay', $with_assets = true) {
        static $assets_emitted = false;
        if (!is_array($festival) || empty($festival['slug'])) return '';
        $slug = (string)$festival['slug'];
        if (!in_array($design, array('design_1', 'design_2', 'design_3'), true)) {
            $design = 'design_1';
        }
        $mode = in_array($mode, array('overlay', 'inline', 'preview'), true) ? $mode : 'overlay';

        $pal = $festival['palette'] ?? array('#287BFF', '#10B981', '#FBBF24');
        $c1 = $pal[0] ?? '#287BFF';
        $c2 = $pal[1] ?? '#10B981';
        $c3 = $pal[2] ?? '#FBBF24';
        $motifs = $festival['motifs'] ?? array('star', 'diamond', 'sparkburst', 'ribbon');
        $particle = $festival['particle'] ?? 'stardust';
        $headline = $festival['headline'] ?? $festival['name'];
        $subline = $festival['subline'] ?? ($festival['tagline'] ?? '');
        $region = $festival['region'] ?? 'Worldwide';

        $ny_extra_attrs = '';
        $ny_outgoing = null;
        $ny_incoming = null;
        if ($slug === 'new_year') {
            list($ny_outgoing, $ny_incoming) = bc_festive_new_year_pair($festival);
            $ny_extra_attrs = sprintf(
                ' data-bc-ny-outgoing="%d" data-bc-ny-incoming="%d"',
                (int)$ny_outgoing,
                (int)$ny_incoming
            );
        }

        $val_extra_attrs = '';
        if (($slug === 'valentine' || bc_festive_is_bespoke_slug($slug)) && in_array($design, array('design_2', 'design_3'), true) && $mode !== 'preview') {
            $val_extra_attrs = ' data-bc-hero-takeover="1"';
        }

        $style_vars = sprintf(
            '--bcf-c1:%s;--bcf-c2:%s;--bcf-c3:%s;',
            bc_festive_e($c1),
            bc_festive_e($c2),
            bc_festive_e($c3)
        );

        ob_start();
        if ($with_assets && !$assets_emitted) {
            $assets_emitted = true;
            echo '<link rel="stylesheet" href="/asset/bc-festive-celebrations.css?v=7">' . "\n";
        }
        ?>
<div class="bc-festive-stage bc-festive--<?php echo bc_festive_e($slug); ?> bc-festive--<?php echo bc_festive_e($design); ?> bc-festive-mode--<?php echo bc_festive_e($mode); ?>"
     data-bc-festive="<?php echo bc_festive_e($slug); ?>"
     data-bc-design="<?php echo bc_festive_e($design); ?>"
     data-bc-particle="<?php echo bc_festive_e($particle); ?>"
     data-bc-c1="<?php echo bc_festive_e($c1); ?>"
     data-bc-c2="<?php echo bc_festive_e($c2); ?>"
     data-bc-c3="<?php echo bc_festive_e($c3); ?>"<?php echo $ny_extra_attrs . $val_extra_attrs; ?>
     style="<?php echo $style_vars; ?>"
     role="region"
     aria-label="<?php echo bc_festive_e($festival['name']); ?>">
    <canvas class="bc-festive-canvas" aria-hidden="true"></canvas>

    <?php if ($slug === 'christmas'): ?>
        <?php echo bc_festive_render_christmas_layers($festival, $design, $mode); ?>
    <?php elseif ($slug === 'new_year'): ?>
        <?php echo bc_festive_render_new_year_layers($festival, $design, $mode, $ny_outgoing, $ny_incoming); ?>
    <?php elseif ($slug === 'valentine'): ?>
        <?php echo bc_festive_render_valentine_layers($festival, $design, $mode); ?>
    <?php elseif (bc_festive_is_bespoke_slug($slug)): ?>
        <?php echo bc_festive_render_bespoke_layers($festival, $design, $mode); ?>
    <?php else: ?>
        <?php if ($design === 'design_1'): ?>
            <div class="bc-festive-aurora" aria-hidden="true">
                <span class="bc-festive-aurora-wave bc-festive-aurora-wave--a"></span>
                <span class="bc-festive-aurora-wave bc-festive-aurora-wave--b"></span>
            </div>
            <div class="bc-festive-orbit-track" aria-hidden="true">
                <?php for ($i = 0; $i < 8; $i++): $m = $motifs[$i % count($motifs)]; ?>
                    <span class="bc-festive-medallion bc-festive-medallion--<?php echo ($i % 3) + 1; ?>" style="--idx:<?php echo $i; ?>">
                        <span class="bc-festive-medallion-spin"><?php echo bc_festive_motif_svg($m); ?></span>
                    </span>
                <?php endfor; ?>
            </div>
        <?php elseif ($design === 'design_2'): ?>
            <div class="bc-festive-lantern-sky" aria-hidden="true">
                <?php for ($i = 0; $i < 7; $i++): $m = $motifs[$i % count($motifs)]; ?>
                    <div class="bc-festive-lantern bc-festive-lantern--<?php echo ($i % 3) + 1; ?>" style="--idx:<?php echo $i; ?>">
                        <span class="bc-festive-lantern-thread"></span>
                        <div class="bc-festive-lantern-glass">
                            <span class="bc-festive-lantern-core"></span>
                            <span class="bc-festive-lantern-glyph"><?php echo bc_festive_motif_svg($m); ?></span>
                        </div>
                    </div>
                <?php endfor; ?>
            </div>
        <?php else: ?>
            <div class="bc-festive-prism-wave" aria-hidden="true">
                <div class="bc-festive-wave-bars">
                    <?php for ($b = 0; $b < 24; $b++): ?>
                        <span class="bc-festive-wave-bar" style="--b:<?php echo $b; ?>"></span>
                    <?php endfor; ?>
                </div>
                <div class="bc-festive-carousel-track">
                    <?php for ($r = 0; $r < 2; $r++): ?>
                        <div class="bc-festive-carousel-seq">
                            <?php foreach ($motifs as $mi => $m): ?>
                                <span class="bc-festive-crest"><?php echo bc_festive_motif_svg($m); ?></span>
                                <span class="bc-festive-crest-sep"><?php echo bc_festive_e($festival['tagline']); ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endfor; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="bc-festive-hud">
            <div class="bc-festive-pill" title="<?php echo bc_festive_e($subline); ?>">
                <span class="bc-festive-pill-icon" aria-hidden="true"><?php echo bc_festive_motif_svg($motifs[0] ?? 'star'); ?></span>
                <span class="bc-festive-pill-copy">
                    <strong class="bc-festive-pill-title"><?php echo bc_festive_e($headline); ?></strong>
                    <span class="bc-festive-pill-meta"><?php echo bc_festive_e($region); ?> · <?php echo bc_festive_e($subline); ?></span>
                </span>
                <?php if ($mode !== 'preview'): ?>
                    <button type="button" class="bc-festive-close" aria-label="Hide celebration banner" data-bc-festive-close="1">&times;</button>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
        <?php
        if ($with_assets) {
            // Emit deferred script once (it binds any stage(s) on the page).
            static $js_emitted = false;
            if (!$js_emitted) {
                $js_emitted = true;
                echo '<script src="/asset/bc-festive-celebrations.js?v=7" defer></script>' . "\n";
            }
        }
        return ob_get_clean();
    }
}

if (!function_exists('bc_festive_render_public_stage')) {
    /**
     * Public landing-page entry point: checks Service Control Center gate (`festive_celebrations`),
     * resolves the automated festival for the current date, picks the configured design
     * (vendor -> superadmin -> design_1), and renders the live-action stage.
     */
    function bc_festive_render_public_stage($vendor_id = null, $opts = array()) {
        $vid = ($vendor_id !== null) ? (int)$vendor_id : (function_exists('resolveVendorID') ? (int)resolveVendorID() : 0);
        if (empty($opts['ignore_service_gate'])) {
            if (function_exists('isServiceEnabled') && !isServiceEnabled('festive_celebrations', $vid > 0 ? $vid : null)) {
                return '';
            }
        }
        $ts = isset($opts['timestamp']) ? (int)$opts['timestamp'] : time();
        $festival = bc_festive_resolve_active($ts, $vid);
        if (!$festival) {
            return '';
        }
        $design = bc_festive_selected_design($festival['slug'], $vid);
        $mode = $opts['mode'] ?? 'overlay';
        return bc_festive_render_stage_markup($festival, $design, $mode, true);
    }
}

if (!function_exists('bc_festive_service_is_on_admin')) {
    function bc_festive_service_is_on_admin($vid) {
        if (function_exists('isServiceEnabled')) {
            return isServiceEnabled('festive_celebrations', (int)$vid);
        }
        return true;
    }
}

if (!function_exists('bc_festive_service_is_on_global')) {
    function bc_festive_service_is_on_global() {
        global $connection_server;
        if (!($connection_server instanceof mysqli)) return true;
        $q = @mysqli_query($connection_server, "SELECT status FROM sas_global_service_control WHERE service_name='festive_celebrations' LIMIT 1");
        if ($q && ($r = mysqli_fetch_assoc($q))) {
            return ((int)$r['status'] === 1);
        }
        return true;
    }
}

if (!function_exists('bc_festive_handle_post')) {
    /**
     * Handle POST submissions for FestiveCelebrations.php in both bc-admin and bc-spadmin.
     */
    function bc_festive_handle_post($area, $vendor_id) {
        global $connection_server;
        $catalog = bc_festive_catalog();
        $is_sp = ($area === 'spadmin');
        $vid = (int)$vendor_id;

        if (isset($_POST['toggle_festive_service'])) {
            $new_status = ((int)($_POST['festive_service_status'] ?? 0) === 1) ? 1 : 0;
            if ($is_sp) {
                @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_global_service_control (id INT AUTO_INCREMENT PRIMARY KEY, service_name VARCHAR(50) NOT NULL UNIQUE, status TINYINT(1) DEFAULT 1)");
                $ex = @mysqli_query($connection_server, "SELECT id FROM sas_global_service_control WHERE service_name='festive_celebrations' LIMIT 1");
                if ($ex && mysqli_num_rows($ex) > 0) {
                    @mysqli_query($connection_server, "UPDATE sas_global_service_control SET status=$new_status WHERE service_name='festive_celebrations'");
                } else {
                    @mysqli_query($connection_server, "INSERT INTO sas_global_service_control (service_name, status) VALUES ('festive_celebrations', $new_status)");
                }
                $_SESSION['product_purchase_response'] = 'Global Festive Celebrations service ' . ($new_status ? 'enabled' : 'disabled') . ' in Service Control Center.';
            } elseif ($vid > 0) {
                @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_control (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT NOT NULL, service_name VARCHAR(50) NOT NULL, status TINYINT(1) DEFAULT 1, UNIQUE KEY vendor_service (vendor_id, service_name))");
                @mysqli_query($connection_server, "INSERT INTO sas_service_control (vendor_id, service_name, status) VALUES ($vid, 'festive_celebrations', $new_status) ON DUPLICATE KEY UPDATE status=$new_status");
                $_SESSION['product_purchase_response'] = 'Festive Celebrations service ' . ($new_status ? 'enabled' : 'disabled') . ' in your Service Control Center.';
            }
            header('Location: FestiveCelebrations.php');
            exit();
        }

        if (isset($_POST['ajax_toggle_festival']) || isset($_POST['toggle_single_festival'])) {
            $slug = isset($_POST['festival_slug']) ? (string)$_POST['festival_slug'] : '';
            $is_on = ((string)($_POST['festival_enabled'] ?? '1') === '1' || (string)($_POST['festival_enabled'] ?? '') === 'true');
            $ok = false;
            if ($slug !== '' && isset($catalog[$slug])) {
                $existing = $is_sp
                    ? bc_festive_super_enabled_map()
                    : ($vid > 0 ? bc_festive_vendor_enabled_map($vid) : array());
                $existing[$slug] = $is_on;
                $clean_map = array();
                foreach ($catalog as $cslug => $cfest) {
                    if (array_key_exists($cslug, $existing)) {
                        $clean_map[$cslug] = $existing[$cslug] ? 1 : 0;
                    }
                }
                $json = json_encode($clean_map, JSON_UNESCAPED_SLASHES);
                if ($is_sp) {
                    if (function_exists('setSuperAdminOption')) {
                        setSuperAdminOption('festive_enabled_json', $json);
                        $ok = true;
                    }
                } elseif ($vid > 0) {
                    if (function_exists('setVendorOption')) {
                        setVendorOption($vid, 'festive_enabled_json', $json);
                        $ok = true;
                    }
                }
            }

            if (isset($_POST['ajax_toggle_festival'])) {
                $enabled_count = 0;
                foreach ($catalog as $cslug => $cfest) {
                    $c_on = $is_sp
                        ? (($clean_map[$cslug] ?? 1) === 1)
                        : bc_festive_is_enabled_for($cslug, $vid);
                    if ($c_on) $enabled_count++;
                }
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(array(
                    'ok' => $ok,
                    'slug' => $slug,
                    'enabled' => $is_on,
                    'enabled_count' => $enabled_count,
                    'total_count' => count($catalog),
                    'message' => ($ok && isset($catalog[$slug]))
                        ? ($catalog[$slug]['name'] . ' turned ' . ($is_on ? 'ON' : 'OFF') . '.')
                        : 'Could not update celebration status.',
                ), JSON_UNESCAPED_SLASHES);
                exit();
            }

            if ($ok && isset($catalog[$slug])) {
                $_SESSION['product_purchase_response'] = $catalog[$slug]['name'] . ' has been turned ' . ($is_on ? 'ON' : 'OFF') . '.';
            }
            header('Location: FestiveCelebrations.php');
            exit();
        }

        if (isset($_POST['save_festive_designs'])) {
            $posted = isset($_POST['designs']) && is_array($_POST['designs']) ? $_POST['designs'] : array();
            $posted_enabled = isset($_POST['enabled']) && is_array($_POST['enabled']) ? $_POST['enabled'] : null;
            $clean = array();
            $clean_enabled = array();
            $allowed = $is_sp
                ? array('design_1', 'design_2', 'design_3')
                : array('default', 'design_1', 'design_2', 'design_3');
            foreach ($catalog as $slug => $fest) {
                $val = isset($posted[$slug]) ? (string)$posted[$slug] : ($is_sp ? 'design_1' : 'default');
                if (!in_array($val, $allowed, true)) {
                    $val = $is_sp ? 'design_1' : 'default';
                }
                if (!$is_sp && $val === 'default') {
                    // inherit platform default
                } else {
                    $clean[$slug] = $val;
                }
                if ($posted_enabled !== null && array_key_exists($slug, $posted_enabled)) {
                    $clean_enabled[$slug] = ((string)$posted_enabled[$slug] === '1') ? 1 : 0;
                }
            }
            $json = json_encode($clean, JSON_UNESCAPED_SLASHES);
            $enabled_json = json_encode($clean_enabled, JSON_UNESCAPED_SLASHES);
            if ($is_sp) {
                if (function_exists('setSuperAdminOption')) {
                    setSuperAdminOption('festive_designs_json', $json);
                    if ($posted_enabled !== null) {
                        setSuperAdminOption('festive_enabled_json', $enabled_json);
                    }
                }
                $_SESSION['product_purchase_response'] = 'Platform-wide festive design & visibility preferences saved successfully.';
            } elseif ($vid > 0) {
                if (function_exists('setVendorOption')) {
                    setVendorOption($vid, 'festive_designs_json', $json);
                    if ($posted_enabled !== null) {
                        setVendorOption($vid, 'festive_enabled_json', $enabled_json);
                    }
                }
                $_SESSION['product_purchase_response'] = 'Your festive design & visibility preferences have been saved successfully.';
            }
            header('Location: FestiveCelebrations.php');
            exit();
        }
    }
}

if (!function_exists('bc_festive_render_control_page')) {
    /**
     * Render the dedicated control center page body for bc-admin and bc-spadmin.
     */
    function bc_festive_render_control_page($area, $vendor_id) {
        $is_sp = ($area === 'spadmin');
        $vid = (int)$vendor_id;
        $catalog = bc_festive_catalog();
        $year = (int)date('Y');
        $active_schedule = bc_festive_resolve_active();
        $active_for_site = $is_sp
            ? bc_festive_resolve_active(null, 0)
            : bc_festive_resolve_active(null, $vid);
        $active = $active_for_site ?: $active_schedule;
        $next = $active_for_site ? null : bc_festive_next_upcoming(null, $is_sp ? 0 : $vid);

        $service_on = $is_sp ? bc_festive_service_is_on_global() : bc_festive_service_is_on_admin($vid);
        $super_map = bc_festive_super_map();
        $vendor_map = $is_sp ? array() : bc_festive_vendor_map($vid);
        $super_enabled_map = bc_festive_super_enabled_map();

        $enabled_total = 0;
        foreach ($catalog as $cslug => $cfest) {
            $c_is_on = $is_sp
                ? (array_key_exists($cslug, $super_enabled_map) ? (bool)$super_enabled_map[$cslug] : true)
                : bc_festive_is_enabled_for($cslug, $vid);
            if ($c_is_on) $enabled_total++;
        }
        $catalog_total = count($catalog);

        $is_saas = true;
        if (function_exists('bc_is_saas_edition')) {
            $is_saas = bc_is_saas_edition();
        } elseif (is_file(__DIR__ . '/bc-edition.php')) {
            include_once(__DIR__ . '/bc-edition.php');
            if (function_exists('bc_is_saas_edition')) $is_saas = bc_is_saas_edition();
        }

        // Initial preview target: active festival or Christmas
        $preview_fest = $active ?: $catalog['christmas'];
        $preview_design = $is_sp
            ? ($super_map[$preview_fest['slug']] ?? 'design_1')
            : bc_festive_selected_design($preview_fest['slug'], $vid);
        $preview_catalog_js = array();
        foreach ($catalog as $slug => $f) {
            $preview_catalog_js[$slug] = array(
                'slug' => $slug,
                'name' => $f['name'],
                'region' => $f['region'],
                'tagline' => $f['tagline'],
                'headline' => $f['headline'],
                'subline' => $f['subline'],
                'particle' => $f['particle'],
                'palette' => $f['palette'],
                'motifs' => $f['motifs'],
                'designs' => $f['designs'],
            );
        }
        $motif_svgs = array();
        foreach (array('snowflake','star','gift','bell','crescent','fanous','lantern','octagram','diya','lotus','blossom','heart','rose','coin','knot','crown','sunburst','butterfly','sparkburst','compass','diamond','ribbon','sparkle') as $mk) {
            $motif_svgs[$mk] = bc_festive_motif_svg($mk);
        }
        ?>
        <link rel="stylesheet" href="../asset/bc-festive-celebrations.css?v=7">
        <style>
            .bcf-admin-hero{background:linear-gradient(135deg,#0f172a,#1e293b);color:#fff;border-radius:20px;padding:24px;margin-bottom:20px;position:relative;overflow:hidden}
            .bcf-preview-shell{background:linear-gradient(160deg,#090d1f,#171336);border:1px solid rgba(255,255,255,.14);border-radius:18px;padding:18px;margin-top:14px;overflow:hidden}
            .bcf-preview-bar{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px;color:#e2e8f0;font-size:.86rem}
            .bcf-fest-card{border:1px solid rgba(15,23,42,.1);border-radius:18px;padding:20px;background:#fff;box-shadow:0 8px 24px -16px rgba(15,23,42,.25);height:100%;transition:opacity .2s ease,border-color .2s ease}
            .bcf-fest-card.is-disabled{background:#f8fafc;border-color:#e2e8f0}
            .bcf-fest-card.is-disabled .bcf-design-opt{opacity:.58}
            .bcf-toggle-wrap{display:inline-flex;align-items:center;gap:8px;padding:5px 10px;border-radius:999px;background:#f1f5f9;border:1px solid #e2e8f0}
            .bcf-toggle-wrap .form-check-input{width:2.4em;height:1.25em;cursor:pointer;margin-top:0}
            .bcf-toggle-state{font-size:.74rem;font-weight:800;letter-spacing:.03em;min-width:26px;text-align:center}
            .bcf-toast{position:fixed;right:20px;bottom:84px;z-index:1060;background:#0f172a;color:#fff;padding:10px 16px;border-radius:12px;font-size:.86rem;font-weight:600;box-shadow:0 16px 32px -12px rgba(15,23,42,.45);opacity:0;transform:translateY(8px);pointer-events:none;transition:opacity .2s ease,transform .2s ease}
            .bcf-toast.is-show{opacity:1;transform:translateY(0)}
            .bcf-swatches{display:inline-flex;gap:5px;vertical-align:middle}
            .bcf-swatch{width:14px;height:14px;border-radius:50%;display:inline-block;border:1px solid rgba(0,0,0,.15)}
            .bcf-design-opt{display:block;border:1.5px solid #e2e8f0;border-radius:14px;padding:12px 14px;margin-bottom:10px;cursor:pointer;transition:all .18s ease;background:#f8fafc}
            .bcf-design-opt:hover{border-color:#6366f1;background:#fff}
            .bcf-design-opt.is-selected{border-color:#4f46e5;background:#eef2ff;box-shadow:0 0 0 3px rgba(79,70,229,.14)}
            .bcf-design-opt input[type="radio"]{margin-right:8px}
            .bcf-design-effect{display:inline-block;font-size:.72rem;font-weight:700;padding:2px 8px;border-radius:999px;background:rgba(79,70,229,.1);color:#4338ca;margin-top:4px}
            .bcf-save-dock{position:sticky;bottom:14px;z-index:20;background:rgba(255,255,255,.94);backdrop-filter:blur(10px);border:1px solid #cbd5e1;border-radius:16px;padding:14px 20px;box-shadow:0 14px 30px -14px rgba(15,23,42,.35)}
            @media (max-width:640px){
                .bcf-admin-hero{padding:14px;border-radius:16px}
                .bcf-preview-shell{padding:10px;border-radius:14px}
                .bcf-fest-card{padding:14px;border-radius:14px}
                .bcf-design-opt{padding:10px 12px}
                .bcf-save-dock{padding:12px 14px;bottom:8px}
                .bcf-save-dock .btn{width:100%}
                .bcf-toast{left:14px;right:14px;bottom:16px;text-align:center}
            }
        </style>

        <section class="section dashboard">
            <div class="bcf-admin-hero shadow-sm">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div>
                        <span class="badge bg-warning text-dark fw-bold mb-2">AUTOMATED WORLDWIDE SCHEDULE</span>
                        <h4 class="fw-bold mb-1">Global Festive Celebrations Control Center</h4>
                        <p class="mb-0 text-white-50 small">
                            Festivals automatically activate on your public landing pages during their global seasonal windows (for example, Christmas starts automatically in the last week of November). Choose which of the 3 live-action cinematic designs appears for each festival.
                        </p>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <form method="post" action="" class="d-inline">
                            <input type="hidden" name="toggle_festive_service" value="1">
                            <input type="hidden" name="festive_service_status" value="<?php echo $service_on ? '0' : '1'; ?>">
                            <button type="submit" class="btn btn-sm <?php echo $service_on ? 'btn-success' : 'btn-outline-warning'; ?>">
                                <i class="bi bi-power me-1"></i>
                                Service Status: <?php echo $service_on ? 'ENABLED (ON)' : 'DISABLED (OFF)'; ?>
                            </button>
                        </form>
                        <a href="ServiceControl.php" class="btn btn-sm btn-light">
                            <i class="bi bi-toggles me-1"></i>Open Service Control Center
                        </a>
                    </div>
                </div>

                <div class="row g-3 mt-2">
                    <div class="col-md-6">
                        <div class="p-3 rounded-4" style="background:rgba(255,255,255,.08)">
                            <div class="d-flex justify-content-between align-items-center gap-2">
                                <div class="small text-white-50">Automated Status Today (<?php echo date('M j, Y'); ?>)</div>
                                <span class="badge bg-light text-dark fw-semibold" id="bcfEnabledCounter"><?php echo (int)$enabled_total; ?> / <?php echo (int)$catalog_total; ?> Enabled</span>
                            </div>
                            <?php if ($active_for_site): ?>
                                <div class="fw-bold fs-6 mt-1 text-warning">
                                    <i class="bi bi-stars me-1"></i>Active Now: <?php echo bc_festive_e($active_for_site['name']); ?>
                                </div>
                                <div class="small text-white-75">Window: <?php echo bc_festive_e($active_for_site['window_label']); ?> · Active Design: <?php echo bc_festive_e(strtoupper(str_replace('_', ' ', $preview_design))); ?></div>
                            <?php elseif ($active_schedule): ?>
                                <div class="fw-bold fs-6 mt-1 text-info">
                                    <i class="bi bi-pause-circle me-1"></i>In Window (Toggled OFF): <?php echo bc_festive_e($active_schedule['name']); ?>
                                </div>
                                <div class="small text-white-75">Currently paused on your site · Toggle it ON below to display immediately.</div>
                            <?php elseif ($next): ?>
                                <div class="fw-bold fs-6 mt-1">
                                    <i class="bi bi-calendar-event me-1 text-info"></i>Next Scheduled: <?php echo bc_festive_e($next['name']); ?>
                                </div>
                                <div class="small text-white-75">Auto-activates: <?php echo bc_festive_e($next['window_label']); ?></div>
                            <?php else: ?>
                                <div class="fw-bold fs-6 mt-1 text-white-75">All celebrations are currently toggled OFF.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 rounded-4" style="background:rgba(255,255,255,.08)">
                            <div class="small text-white-50">Scope &amp; Control Hierarchy</div>
                            <div class="fw-bold fs-6 mt-1">
                                <?php echo $is_sp ? 'Super Admin Global Defaults (All Vendors)' : ($is_saas ? 'Vendor Admin Design Overrides' : 'Site Owner Festive Designs'); ?>
                            </div>
                            <div class="small text-white-75">
                                <?php echo $is_sp
                                    ? 'Designs selected here serve as the platform default for every vendor unless customized.'
                                    : ($is_saas
                                        ? 'Pick any of the 3 cinematic designs per festival or inherit the Super Admin platform default.'
                                        : 'Pick any of the 3 cinematic designs for each automated celebration on your landing pages.'); ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="bcf-preview-shell">
                    <div class="bcf-preview-bar">
                        <div>
                            <i class="bi bi-play-circle-fill text-warning me-1"></i>
                            <strong>Live Cinematic Preview Stage:</strong>
                            <span id="bcfPreviewTitle"><?php echo bc_festive_e($preview_fest['name']); ?></span>
                            — <span id="bcfPreviewDesignLabel" class="text-info"><?php echo bc_festive_e($preview_fest['designs'][$preview_design]['name']); ?></span>
                        </div>
                        <div class="d-flex gap-1">
                            <button type="button" class="btn btn-xs btn-sm btn-outline-light py-0 px-2" data-bcf-stage-design="design_1">Design 1</button>
                            <button type="button" class="btn btn-xs btn-sm btn-outline-light py-0 px-2" data-bcf-stage-design="design_2">Design 2</button>
                            <button type="button" class="btn btn-xs btn-sm btn-outline-light py-0 px-2" data-bcf-stage-design="design_3">Design 3</button>
                        </div>
                    </div>
                    <div id="bcfLivePreviewMount">
                        <?php echo bc_festive_render_stage_markup($preview_fest, $preview_design, 'preview', false); ?>
                    </div>
                </div>
            </div>

            <form method="post" action="" id="bcfFestiveForm">
                <input type="hidden" name="save_festive_designs" value="1">
                <div class="row g-3">
                    <?php foreach ($catalog as $slug => $fest):
                        $win = bc_festive_current_year_window($slug, $year);
                        $sp_choice = $super_map[$slug] ?? 'design_1';
                        $cur_choice = $is_sp ? $sp_choice : ($vendor_map[$slug] ?? 'default');
                        $effective = $is_sp ? $sp_choice : bc_festive_selected_design($slug, $vid);
                        $is_currently_live = ($active_schedule && $active_schedule['slug'] === $slug);
                        $is_fest_on = $is_sp
                            ? (array_key_exists($slug, $super_enabled_map) ? (bool)$super_enabled_map[$slug] : true)
                            : bc_festive_is_enabled_for($slug, $vid);
                        $toggle_id = 'bcfToggle_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $slug);
                    ?>
                    <div class="col-lg-6">
                        <div class="bcf-fest-card<?php echo $is_fest_on ? '' : ' is-disabled'; ?>" data-bcf-card-slug="<?php echo bc_festive_e($slug); ?>">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                                <div>
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <h5 class="fw-bold mb-0"><?php echo bc_festive_e($fest['name']); ?></h5>
                                        <?php if ($is_currently_live): ?>
                                            <span class="badge <?php echo $is_fest_on ? 'bg-success' : 'bg-secondary'; ?>" data-bcf-live-badge="<?php echo bc_festive_e($slug); ?>">
                                                <?php echo $is_fest_on ? 'LIVE TODAY' : 'IN WINDOW · OFF'; ?>
                                            </span>
                                        <?php endif; ?>
                                        <span class="bcf-swatches" aria-hidden="true">
                                            <?php foreach ($fest['palette'] as $hex): ?>
                                                <span class="bcf-swatch" style="background:<?php echo bc_festive_e($hex); ?>"></span>
                                            <?php endforeach; ?>
                                        </span>
                                    </div>
                                    <div class="small text-muted mt-1">
                                        <i class="bi bi-globe2 me-1"></i><?php echo bc_festive_e($fest['region']); ?>
                                        · <i class="bi bi-calendar3 ms-1 me-1"></i>Auto Window: <strong><?php echo bc_festive_e($win ? $win['label'] : $fest['schedule_note']); ?></strong>
                                    </div>
                                    <div class="small text-secondary"><?php echo bc_festive_e($fest['schedule_note']); ?></div>
                                </div>
                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                    <label class="bcf-toggle-wrap form-check form-switch mb-0" for="<?php echo bc_festive_e($toggle_id); ?>" title="Toggle <?php echo bc_festive_e($fest['name']); ?> ON or OFF">
                                        <input type="hidden" name="enabled[<?php echo bc_festive_e($slug); ?>]" value="0">
                                        <input class="form-check-input bcf-fest-toggle"
                                               type="checkbox"
                                               role="switch"
                                               id="<?php echo bc_festive_e($toggle_id); ?>"
                                               name="enabled[<?php echo bc_festive_e($slug); ?>]"
                                               value="1"
                                               data-bcf-toggle-slug="<?php echo bc_festive_e($slug); ?>"
                                               <?php echo $is_fest_on ? 'checked' : ''; ?>>
                                        <span class="bcf-toggle-state <?php echo $is_fest_on ? 'text-success' : 'text-secondary'; ?>" data-bcf-toggle-label="<?php echo bc_festive_e($slug); ?>">
                                            <?php echo $is_fest_on ? 'ON' : 'OFF'; ?>
                                        </span>
                                    </label>
                                    <button type="button"
                                            class="btn btn-sm btn-outline-primary flex-shrink-0"
                                            data-bcf-preview-slug="<?php echo bc_festive_e($slug); ?>"
                                            data-bcf-preview-design="<?php echo bc_festive_e($effective); ?>">
                                        <i class="bi bi-eye me-1"></i>Preview
                                    </button>
                                </div>
                            </div>

                            <?php if (!$is_sp && $is_saas): ?>
                            <label class="bcf-design-opt <?php echo $cur_choice === 'default' ? 'is-selected' : ''; ?>">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="fw-semibold">
                                        <input type="radio" name="designs[<?php echo bc_festive_e($slug); ?>]" value="default" <?php echo $cur_choice === 'default' ? 'checked' : ''; ?>>
                                        Use Super Admin Platform Default (currently <?php echo bc_festive_e(ucwords(str_replace('_', ' ', $sp_choice))); ?>)
                                    </span>
                                </div>
                            </label>
                            <?php endif; ?>

                            <?php foreach (array('design_1', 'design_2', 'design_3') as $dkey):
                                $dmeta = $fest['designs'][$dkey];
                                $checked = ($cur_choice === $dkey) || (!$is_sp && !$is_saas && $cur_choice === 'default' && $dkey === 'design_1');
                            ?>
                            <label class="bcf-design-opt <?php echo $checked ? 'is-selected' : ''; ?>">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                    <div>
                                        <div class="fw-bold text-dark">
                                            <input type="radio"
                                                   name="designs[<?php echo bc_festive_e($slug); ?>]"
                                                   value="<?php echo bc_festive_e($dkey); ?>"
                                                   <?php echo $checked ? 'checked' : ''; ?>>
                                            <?php echo bc_festive_e(strtoupper(str_replace('_', ' ', $dkey))); ?>: <?php echo bc_festive_e($dmeta['name']); ?>
                                        </div>
                                        <span class="bcf-design-effect"><?php echo bc_festive_e($dmeta['effect']); ?></span>
                                        <div class="small text-muted mt-1"><?php echo bc_festive_e($dmeta['summary']); ?></div>
                                    </div>
                                    <button type="button"
                                            class="btn btn-sm btn-light border flex-shrink-0"
                                            data-bcf-preview-slug="<?php echo bc_festive_e($slug); ?>"
                                            data-bcf-preview-design="<?php echo bc_festive_e($dkey); ?>">
                                        Watch
                                    </button>
                                </div>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="bcf-save-dock mt-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div class="small text-muted">
                        Toggle any celebration ON/OFF individually (saves immediately) or customize designs and click Save.
                    </div>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-check2-circle me-1"></i>Save Festive Design &amp; Status Selections
                    </button>
                </div>
            </form>
            <div id="bcfToggleToast" class="bcf-toast" role="status" aria-live="polite"></div>
        </section>

        <script>
        window.BC_FESTIVE_ADMIN_CATALOG = <?php echo json_encode($preview_catalog_js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
        window.BC_FESTIVE_MOTIF_SVGS = <?php echo json_encode($motif_svgs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
        window.BC_FESTIVE_CHRISTMAS_PREVIEWS = <?php echo json_encode(array(
            'design_1' => bc_festive_render_stage_markup($catalog['christmas'], 'design_1', 'preview', false),
            'design_2' => bc_festive_render_stage_markup($catalog['christmas'], 'design_2', 'preview', false),
            'design_3' => bc_festive_render_stage_markup($catalog['christmas'], 'design_3', 'preview', false),
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
        window.BC_FESTIVE_NEW_YEAR_PREVIEWS = <?php echo json_encode(array(
            'design_1' => bc_festive_render_stage_markup($catalog['new_year'], 'design_1', 'preview', false),
            'design_2' => bc_festive_render_stage_markup($catalog['new_year'], 'design_2', 'preview', false),
            'design_3' => bc_festive_render_stage_markup($catalog['new_year'], 'design_3', 'preview', false),
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
        window.BC_FESTIVE_VALENTINE_PREVIEWS = <?php echo json_encode(array(
            'design_1' => bc_festive_render_stage_markup($catalog['valentine'], 'design_1', 'preview', false),
            'design_2' => bc_festive_render_stage_markup($catalog['valentine'], 'design_2', 'preview', false),
            'design_3' => bc_festive_render_stage_markup($catalog['valentine'], 'design_3', 'preview', false),
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
        window.BC_FESTIVE_BESPOKE_PREVIEWS = <?php
            $bespoke_previews = array();
            foreach (bc_festive_bespoke_slugs() as $bslug) {
                if (isset($catalog[$bslug])) {
                    $bespoke_previews[$bslug] = array(
                        'design_1' => bc_festive_render_stage_markup($catalog[$bslug], 'design_1', 'preview', false),
                        'design_2' => bc_festive_render_stage_markup($catalog[$bslug], 'design_2', 'preview', false),
                        'design_3' => bc_festive_render_stage_markup($catalog[$bslug], 'design_3', 'preview', false),
                    );
                }
            }
            echo json_encode($bespoke_previews, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        ?>;
        </script>
        <script src="../asset/bc-festive-celebrations.js?v=7" defer></script>
        <?php
    }
}
