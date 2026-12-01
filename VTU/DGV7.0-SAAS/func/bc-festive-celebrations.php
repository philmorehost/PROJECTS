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
            'lunar_new_year' => array(
                2024 => '2024-02-10', 2025 => '2025-01-29', 2026 => '2026-02-17',
                2027 => '2027-02-06', 2028 => '2028-01-26', 2029 => '2029-02-13',
                2030 => '2030-02-03', 2031 => '2031-01-23', 2032 => '2032-02-11',
                2033 => '2033-01-31', 2034 => '2034-02-19', 2035 => '2035-02-08',
                2036 => '2036-01-28', 2037 => '2037-02-15', 2038 => '2038-02-04',
            ),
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
                'palette' => array('#0F766E', '#E11D48', '#FBBF24'),
                'motifs' => array('snowflake', 'star', 'gift', 'bell'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Northern Aurora Ribbon & Crystal Orbit',
                        'effect' => 'Aurora Glow · Wave · 3D Rolling Snowflakes',
                        'summary' => 'Flowing evergreen-crimson northern lights ribbon with 3D spinning crystal snowflakes & star medallions.',
                    ),
                    'design_2' => array(
                        'name' => 'Frosted Celestial Lanterns & Snow Mist',
                        'effect' => 'Floating Lanterns · Pulse Bloom · Drifting Snow',
                        'summary' => 'Translucent star-cut glass lanterns swaying in 3D depth above live falling snow crystals.',
                    ),
                    'design_3' => array(
                        'name' => 'Velvet Holiday Wave & Rolling Prism Crests',
                        'effect' => 'Kinetic Ribbon · Rolling Crests · Spark Burst',
                        'summary' => 'Continuous gliding ruby-gold ribbon marquee with rolling holiday crests and shimmering frost bursts.',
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
                'schedule_note' => 'Auto-activates Dec 27 – Jan 7',
                'priority' => 92,
                'particle' => 'fireworks',
                'palette' => array('#1D4ED8', '#F59E0B', '#38BDF8'),
                'motifs' => array('sparkburst', 'compass', 'crown', 'diamond'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Midnight Champagne Aurora & Star Orbit',
                        'effect' => 'Sapphire Glow · Wave · Rolling Diamond Seals',
                        'summary' => 'Deep midnight-gold silk wave crowned with 3D rotating champagne starbursts.',
                    ),
                    'design_2' => array(
                        'name' => 'Skyline Countdown Lanterns & Gold Sparks',
                        'effect' => 'Swaying Glass Orbs · Rising Gold Sparkfall',
                        'summary' => 'Suspended prism countdown lanterns floating above ascending champagne gold firework embers.',
                    ),
                    'design_3' => array(
                        'name' => 'Celebration Firework Wave & Rolling Crests',
                        'effect' => 'Spectrum Wave · Tumbling Prism Confetti',
                        'summary' => 'Electric sky-blue & gold kinetic marquee rippling with celebratory starbursts.',
                    ),
                ),
            ),
            'lunar_new_year' => array(
                'slug' => 'lunar_new_year',
                'name' => 'Lunar / Chinese New Year',
                'region' => 'East & Southeast Asia · Global',
                'tagline' => 'Prosperity, Fortune & Renewal',
                'headline' => 'Happy Lunar New Year · Gong Xi Fa Cai',
                'subline' => 'Wishing abundant prosperity, harmony & bright momentum ahead',
                'schedule_note' => 'Auto-activates 7 days before Lunar New Moon through Lantern Festival',
                'priority' => 86,
                'particle' => 'embers',
                'palette' => array('#DC2626', '#F59E0B', '#FB7185'),
                'motifs' => array('lantern', 'coin', 'blossom', 'knot'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Imperial Vermilion Ribbon & Fortune Orbit',
                        'effect' => 'Crimson Silk Wave · Spinning Gold Coins',
                        'summary' => 'Luminous crimson-gold ribbon flowing beneath 3D rolling prosperity coin & blossom seals.',
                    ),
                    'design_2' => array(
                        'name' => 'Drifting Origami Sky Lanterns & Ember Dust',
                        'effect' => 'Glowing Paper Lanterns · Rising Embers',
                        'summary' => 'Warm-lit vermilion origami lanterns swaying softly with floating golden fortune sparks.',
                    ),
                    'design_3' => array(
                        'name' => 'Blossom Kinetic Wave & Imperial Crest Roll',
                        'effect' => 'Petal Drift · Rolling Crimson-Gold Crests',
                        'summary' => 'Dynamic plum-blossom and imperial gold wave carousel radiating festive motion.',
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
                'palette' => array('#E11D48', '#EC4899', '#FBBF24'),
                'motifs' => array('heart', 'sparkle', 'ribbon', 'rose'),
                'designs' => array(
                    'design_1' => array(
                        'name' => 'Velvet Rose Aurora & Spinning Heart Prisms',
                        'effect' => 'Rose Glow · Wave · 3D Heart Medallions',
                        'summary' => 'Silky magenta-rose aurora wave carrying faceted 3D spinning heart prisms.',
                    ),
                    'design_2' => array(
                        'name' => 'Crystal Rose Lanterns & Floating Petals',
                        'effect' => 'Glowing Heart Capsules · Petal Drift',
                        'summary' => 'Soft coral glass capsules pulsing with warm light over drifting rose-gold petals.',
                    ),
                    'design_3' => array(
                        'name' => 'Heartbeat Prism Wave & Silk Marquee',
                        'effect' => 'Pulse Wave · Rolling Coral-Gold Crests',
                        'summary' => 'Rhythmic neon-rose wave and gliding romantic crests across a sleek frosted band.',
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
                        'name' => 'Moonlit Emerald Ribbon & Crescent Orbit',
                        'effect' => 'Emerald-Indigo Glow · Rotating Crescent Seals',
                        'summary' => 'Serene emerald & twilight silk wave illuminated by orbiting golden crescent crests.',
                    ),
                    'design_2' => array(
                        'name' => 'Swaying Fanous Lanterns & Celestial Mist',
                        'effect' => 'Brass Fanous Sway · Twinkling Starlight',
                        'summary' => 'Faceted golden fanous lanterns glowing against drifting sapphire-gold stardust.',
                    ),
                    'design_3' => array(
                        'name' => 'Arabesque Star Wave & Rolling Gold Seals',
                        'effect' => 'Geometric Wave · Rolling Octagram Medallions',
                        'summary' => 'Kinetic eight-point star marquee flowing on an illuminated emerald-amber wave.',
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
                        'name' => 'Royal Hilal Aurora & Spinning Gold Stars',
                        'effect' => 'Teal-Gold Glow · Wave · 3D Hilal Seals',
                        'summary' => 'Luminous royal teal & gold wave with spinning crescent and star medallions.',
                    ),
                    'design_2' => array(
                        'name' => 'Radiant Eid Lanterns & Gold Sparkfall',
                        'effect' => 'Floating Lantern Glow · Falling Gold Dust',
                        'summary' => 'Festive jewel-toned lanterns swaying gently above shimmering golden celebratory sparks.',
                    ),
                    'design_3' => array(
                        'name' => 'Mubarak Prism Wave & Rolling Crests',
                        'effect' => 'Kinetic Ribbon · Rolling Starlight Prisms',
                        'summary' => 'Joyful amethyst-gold spectrum wave pulsing with rolling geometric Eid motifs.',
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
                        'name' => 'Spring Aurora Ribbon & Botanical Orbit',
                        'effect' => 'Lavender-Mint Glow · Spinning Sun Seals',
                        'summary' => 'Fresh lavender & mint-gold aurora wave with 3D rotating spring blossom crests.',
                    ),
                    'design_2' => array(
                        'name' => 'Floating Pastel Glass Orbs & Petal Mist',
                        'effect' => 'Glowing Pastel Capsules · Drifting Petals',
                        'summary' => 'Iridescent frosted glass capsules bobbing lightly with soft springtime sparkles.',
                    ),
                    'design_3' => array(
                        'name' => 'Sunlit Blossom Wave & Rolling Crests',
                        'effect' => 'Pastel Kinetic Wave · Rolling Spring Seals',
                        'summary' => 'Vibrant prism ribbon gliding with blooming petals and golden morning shimmer.',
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
                        'name' => 'Pan-African Silk Ribbon & Sun Orbit',
                        'effect' => 'Emerald-Gold-Ruby Wave · 3D Sun Crests',
                        'summary' => 'Radiant emerald, gold & crimson aurora ribbon with rotating unity sun medallions.',
                    ),
                    'design_2' => array(
                        'name' => 'Heritage Sky Lanterns & Savanna Sparks',
                        'effect' => 'Warm Gold Lanterns · Rising Amber Dust',
                        'summary' => 'Glowing pan-African heritage lanterns drifting over warm golden spark particles.',
                    ),
                    'design_3' => array(
                        'name' => 'Ubuntu Rhythm Wave & Rolling Prism Seals',
                        'effect' => 'Geometric Kente Wave · Rolling Gold Crests',
                        'summary' => 'Bold rhythmic ribbon waving with kinetic geometric crests and celebratory glow.',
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
                        'name' => 'Sapphire Crescent Ribbon & Star Orbit',
                        'effect' => 'Sapphire-Amber Glow · Rolling Star Seals',
                        'summary' => 'Deep sapphire and burnished amber aurora ribbon with spinning celestial medallions.',
                    ),
                    'design_2' => array(
                        'name' => 'Sanctuary Glass Lanterns & Starry Drift',
                        'effect' => 'Golden Lantern Sway · Celestial Stardust',
                        'summary' => 'Suspended sapphire-gold lanterns breathing warm light over drifting stardust.',
                    ),
                    'design_3' => array(
                        'name' => 'Golden Heritage Wave & Orbiting Prisms',
                        'effect' => 'Emerald-Gold Wave · Rolling Crescent Crests',
                        'summary' => 'Smooth festive wave carousel adorned with rotating crescents and warm spark bursts.',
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
                        'name' => 'Starlight Aurora & Orbiting Liberty Stars',
                        'effect' => 'Cobalt-Crimson Glow · Rolling Star Seals',
                        'summary' => 'Electric cobalt-crimson ribbon gliding behind 3D spinning starlight medallions.',
                    ),
                    'design_2' => array(
                        'name' => 'Skyline Sparkler Lanterns & Comet Mist',
                        'effect' => 'Glowing Sky Capsules · Firework Sparks',
                        'summary' => 'Luminous floating glass capsules illuminated by rising silver-ruby firework sparks.',
                    ),
                    'design_3' => array(
                        'name' => 'Kinetic Liberty Wave & Rolling Starbursts',
                        'effect' => 'Tricolor Spectrum Wave · Confetti Burst',
                        'summary' => 'High-energy kinetic wave ribbon rippling with rotating starburst crests.',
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
                        'name' => 'Emerald-Ivory Silk Ribbon & Unity Orbit',
                        'effect' => 'Naija Emerald Glow · Rolling Unity Seals',
                        'summary' => 'Flowing Nigerian emerald & ivory silk wave with spinning gold unity star seals.',
                    ),
                    'design_2' => array(
                        'name' => 'Green-Gold Heritage Lanterns & Emerald Mist',
                        'effect' => 'Swaying Emerald Lanterns · Gold Shimmer',
                        'summary' => 'Radiant emerald & champagne glass lanterns floating above ascending golden dust.',
                    ),
                    'design_3' => array(
                        'name' => 'Naija Pride Kinetic Wave & Prism Crests',
                        'effect' => 'Emerald Spectrum Wave · Rolling Starbursts',
                        'summary' => 'Electric green-white-gold celebratory ribbon with kinetic tumbling crests.',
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
                        'name' => 'Saffron-Plum Aurora & Lotus Mandala Orbit',
                        'effect' => 'Saffron-Magenta Glow · 3D Lotus Seals',
                        'summary' => 'Rich saffron, magenta & royal plum silk aurora with spinning lotus mandalas.',
                    ),
                    'design_2' => array(
                        'name' => 'Floating Glowing Diyas & Golden Spark Rise',
                        'effect' => 'Flickering Diya Lanterns · Ember Sparkfall',
                        'summary' => 'Luminous floating diya light capsules swaying over ascending golden festive sparks.',
                    ),
                    'design_3' => array(
                        'name' => 'Rangoli Prism Wave & Sparkler Carousel',
                        'effect' => 'Vibrant Rangoli Wave · Rolling Gold Crests',
                        'summary' => 'Multi-layered rangoli spectrum ribbon bursting with kinetic firework sparkles.',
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
                        'name' => 'Autumn Silk Aurora & Harvest Sun Orbit',
                        'effect' => 'Amber-Copper Glow · Rolling Sun Seals',
                        'summary' => 'Warm burnished amber & copper silk wave with 3D spinning harvest sun crests.',
                    ),
                    'design_2' => array(
                        'name' => 'Warm Amber Lanterns & Maple Spark Drift',
                        'effect' => 'Amber Glass Lanterns · Drifting Gold Sparks',
                        'summary' => 'Cozy amber-lit glass lanterns floating gently amidst falling autumn gold sparks.',
                    ),
                    'design_3' => array(
                        'name' => 'Golden Harvest Wave & Rolling Gratitude Seals',
                        'effect' => 'Autumn Spectrum Wave · Kinetic Crests',
                        'summary' => 'Smooth terracotta-gold wave marquee celebrating harvest abundance in motion.',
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
                        'name' => 'Cobalt-Silver Aurora & Starlight Orbit',
                        'effect' => 'Cobalt-Frost Glow · Spinning Star Seals',
                        'summary' => 'Royal cobalt and frost-silver wave illuminated by 3D spinning star medallions.',
                    ),
                    'design_2' => array(
                        'name' => 'Candlelight Glass Lanterns & Silver Dust',
                        'effect' => 'Warm Candle Glow · Drifting Silver Mist',
                        'summary' => 'Luminous cobalt-gold glass capsules breathing gentle candlelight over silver dust.',
                    ),
                    'design_3' => array(
                        'name' => 'Festival of Lights Wave & Prism Crests',
                        'effect' => 'Sapphire Spectrum Wave · Rolling Gold Stars',
                        'summary' => 'Smooth sapphire-gold kinetic ribbon celebrating the Festival of Lights.',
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
                // Dec 27 of $year through Jan 7 of ($year + 1)
                $y2 = $y + 1;
                return array($mk("$y-12-27"), $mk("$y2-01-07") + $day - 1, $mk("$y2-01-01"));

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

            case 'lunar_new_year':
                if (isset($lunar['lunar_new_year'][$y])) {
                    $peak = $mk($lunar['lunar_new_year'][$y]);
                    return array($peak - 7 * $day, $peak + 8 * $day - 1, $peak);
                }
                return array($mk("$y-01-25"), $mk("$y-02-08") + $day - 1, $mk("$y-02-01"));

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
     * Includes 'window_start', 'window_end', 'peak_ts', 'window_label'.
     */
    function bc_festive_resolve_active($timestamp = null) {
        $ts = ($timestamp !== null) ? (int)$timestamp : time();
        $year = (int)date('Y', $ts);
        $catalog = bc_festive_catalog();
        $matches = array();

        foreach ($catalog as $slug => $fest) {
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
     */
    function bc_festive_next_upcoming($timestamp = null) {
        $ts = ($timestamp !== null) ? (int)$timestamp : time();
        $year = (int)date('Y', $ts);
        $catalog = bc_festive_catalog();
        $best = null;

        foreach ($catalog as $slug => $fest) {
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

        $style_vars = sprintf(
            '--bcf-c1:%s;--bcf-c2:%s;--bcf-c3:%s;',
            bc_festive_e($c1),
            bc_festive_e($c2),
            bc_festive_e($c3)
        );

        ob_start();
        if ($with_assets && !$assets_emitted) {
            $assets_emitted = true;
            echo '<link rel="stylesheet" href="/asset/bc-festive-celebrations.css?v=1">' . "\n";
        }
        ?>
<div class="bc-festive-stage bc-festive--<?php echo bc_festive_e($slug); ?> bc-festive--<?php echo bc_festive_e($design); ?> bc-festive-mode--<?php echo bc_festive_e($mode); ?>"
     data-bc-festive="<?php echo bc_festive_e($slug); ?>"
     data-bc-design="<?php echo bc_festive_e($design); ?>"
     data-bc-particle="<?php echo bc_festive_e($particle); ?>"
     data-bc-c1="<?php echo bc_festive_e($c1); ?>"
     data-bc-c2="<?php echo bc_festive_e($c2); ?>"
     data-bc-c3="<?php echo bc_festive_e($c3); ?>"
     style="<?php echo $style_vars; ?>"
     role="region"
     aria-label="<?php echo bc_festive_e($festival['name']); ?>">
    <canvas class="bc-festive-canvas" aria-hidden="true"></canvas>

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
</div>
        <?php
        if ($with_assets) {
            // Emit deferred script once (it binds any stage(s) on the page).
            static $js_emitted = false;
            if (!$js_emitted) {
                $js_emitted = true;
                echo '<script src="/asset/bc-festive-celebrations.js?v=1" defer></script>' . "\n";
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
        $festival = bc_festive_resolve_active($ts);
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

        if (isset($_POST['save_festive_designs'])) {
            $posted = isset($_POST['designs']) && is_array($_POST['designs']) ? $_POST['designs'] : array();
            $clean = array();
            $allowed = $is_sp
                ? array('design_1', 'design_2', 'design_3')
                : array('default', 'design_1', 'design_2', 'design_3');
            foreach ($catalog as $slug => $fest) {
                $val = isset($posted[$slug]) ? (string)$posted[$slug] : ($is_sp ? 'design_1' : 'default');
                if (!in_array($val, $allowed, true)) {
                    $val = $is_sp ? 'design_1' : 'default';
                }
                if (!$is_sp && $val === 'default') {
                    continue;
                }
                $clean[$slug] = $val;
            }
            $json = json_encode($clean, JSON_UNESCAPED_SLASHES);
            if ($is_sp) {
                if (function_exists('setSuperAdminOption')) {
                    setSuperAdminOption('festive_designs_json', $json);
                }
                $_SESSION['product_purchase_response'] = 'Platform-wide festive design preferences saved successfully.';
            } elseif ($vid > 0) {
                if (function_exists('setVendorOption')) {
                    setVendorOption($vid, 'festive_designs_json', $json);
                }
                $_SESSION['product_purchase_response'] = 'Your festive design preferences have been saved successfully.';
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
        $active = bc_festive_resolve_active();
        $next = $active ? null : bc_festive_next_upcoming();

        $service_on = $is_sp ? bc_festive_service_is_on_global() : bc_festive_service_is_on_admin($vid);
        $super_map = bc_festive_super_map();
        $vendor_map = $is_sp ? array() : bc_festive_vendor_map($vid);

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
        <link rel="stylesheet" href="../asset/bc-festive-celebrations.css?v=1">
        <style>
            .bcf-admin-hero{background:linear-gradient(135deg,#0f172a,#1e293b);color:#fff;border-radius:20px;padding:24px;margin-bottom:20px;position:relative;overflow:hidden}
            .bcf-preview-shell{background:linear-gradient(160deg,#090d1f,#171336);border:1px solid rgba(255,255,255,.14);border-radius:18px;padding:18px;margin-top:14px;overflow:hidden}
            .bcf-preview-bar{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px;color:#e2e8f0;font-size:.86rem}
            .bcf-fest-card{border:1px solid rgba(15,23,42,.1);border-radius:18px;padding:20px;background:#fff;box-shadow:0 8px 24px -16px rgba(15,23,42,.25);height:100%}
            .bcf-swatches{display:inline-flex;gap:5px;vertical-align:middle}
            .bcf-swatch{width:14px;height:14px;border-radius:50%;display:inline-block;border:1px solid rgba(0,0,0,.15)}
            .bcf-design-opt{display:block;border:1.5px solid #e2e8f0;border-radius:14px;padding:12px 14px;margin-bottom:10px;cursor:pointer;transition:all .18s ease;background:#f8fafc}
            .bcf-design-opt:hover{border-color:#6366f1;background:#fff}
            .bcf-design-opt.is-selected{border-color:#4f46e5;background:#eef2ff;box-shadow:0 0 0 3px rgba(79,70,229,.14)}
            .bcf-design-opt input[type="radio"]{margin-right:8px}
            .bcf-design-effect{display:inline-block;font-size:.72rem;font-weight:700;padding:2px 8px;border-radius:999px;background:rgba(79,70,229,.1);color:#4338ca;margin-top:4px}
            .bcf-save-dock{position:sticky;bottom:14px;z-index:20;background:rgba(255,255,255,.94);backdrop-filter:blur(10px);border:1px solid #cbd5e1;border-radius:16px;padding:14px 20px;box-shadow:0 14px 30px -14px rgba(15,23,42,.35)}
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
                            <div class="small text-white-50">Automated Status Today (<?php echo date('M j, Y'); ?>)</div>
                            <?php if ($active): ?>
                                <div class="fw-bold fs-6 mt-1 text-warning">
                                    <i class="bi bi-stars me-1"></i>Active Now: <?php echo bc_festive_e($active['name']); ?>
                                </div>
                                <div class="small text-white-75">Window: <?php echo bc_festive_e($active['window_label']); ?> · Active Design: <?php echo bc_festive_e(strtoupper(str_replace('_', ' ', $preview_design))); ?></div>
                            <?php elseif ($next): ?>
                                <div class="fw-bold fs-6 mt-1">
                                    <i class="bi bi-calendar-event me-1 text-info"></i>Next Scheduled: <?php echo bc_festive_e($next['name']); ?>
                                </div>
                                <div class="small text-white-75">Auto-activates: <?php echo bc_festive_e($next['window_label']); ?></div>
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
                        $is_currently_live = ($active && $active['slug'] === $slug);
                    ?>
                    <div class="col-lg-6">
                        <div class="bcf-fest-card">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <div>
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <h5 class="fw-bold mb-0"><?php echo bc_festive_e($fest['name']); ?></h5>
                                        <?php if ($is_currently_live): ?>
                                            <span class="badge bg-success">LIVE TODAY</span>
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
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary flex-shrink-0"
                                        data-bcf-preview-slug="<?php echo bc_festive_e($slug); ?>"
                                        data-bcf-preview-design="<?php echo bc_festive_e($effective); ?>">
                                    <i class="bi bi-eye me-1"></i>Preview
                                </button>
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
                                <div class="d-flex justify-content-between align-items-start gap-2">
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
                        Dates stay 100% automated globally. Saving updates only which of the 3 live-action designs renders when each celebration starts.
                    </div>
                    <button type="submit" class="btn btn-primary px-4">
                        <i class="bi bi-check2-circle me-1"></i>Save Festive Design Selections
                    </button>
                </div>
            </form>
        </section>

        <script>
        window.BC_FESTIVE_ADMIN_CATALOG = <?php echo json_encode($preview_catalog_js, JSON_UNESCAPED_SLASHES); ?>;
        window.BC_FESTIVE_MOTIF_SVGS = <?php echo json_encode($motif_svgs, JSON_UNESCAPED_SLASHES); ?>;
        </script>
        <script src="../asset/bc-festive-celebrations.js?v=1" defer></script>
        <?php
    }
}
