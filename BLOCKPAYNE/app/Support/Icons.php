<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Crisp, zero-dependency inline SVG vector icon library for navigation menus, mobile tabs, and actions.
 */
final class Icons
{
    public static function svg(string $name, int $size = 18, string $extraClass = ''): string
    {
        $cls = trim('bp-icon ' . $extraClass);
        $paths = match ($name) {
            'grid'     => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/>',
            'receipt'  => '<path d="M4 2v20l2.5-1.5L9 22l3-1.5L15 22l2.5-1.5L20 22V2l-2.5 1.5L15 2l-3 1.5L9 2 6.5 3.5 4 2z"/><path d="M8 9h8"/><path d="M8 13h8"/><path d="M8 17h5"/>',
            'wallet'   => '<path d="M19 7V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-2"/><rect x="15" y="9" width="7" height="6" rx="1.5"/><circle cx="18" cy="12" r="0.8" fill="currentColor"/>',
            'link'     => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
            'zap'      => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
            'code'     => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/><line x1="14" y1="4" x2="10" y2="20"/>',
            'book'     => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
            'sliders'  => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
            'users'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'shield'   => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
            'shield-check' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/>',
            'edit'     => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>',
            'mail'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
            'globe'    => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
            'server'   => '<rect x="2" y="2" width="20" height="8" rx="2"/><rect x="2" y="14" width="20" height="8" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/>',
            'search'   => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
            'plus'     => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'logout'   => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
            'menu'     => '<line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>',
            'close'    => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'copy'     => '<rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
            'refresh'  => '<polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/>',
            'rotate-ccw' => '<path d="M1 4v6h6"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>',
            'alert-triangle' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
            'shield-alert' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
            'external' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
            'check'    => '<polyline points="20 6 9 17 4 12"/>',
            'clock'    => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
            'history'  => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
            'key'      => '<path d="m21 2-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"/>',
            'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'package'  => '<path d="m16.5 9.4-9-5.19"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/>',
            'arrow-right' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
            'gift'     => '<polyline points="20 12 20 22 4 22 4 12"/><rect x="2" y="7" width="20" height="5"/><line x1="12" y1="22" x2="12" y2="7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/>',
            'trash'    => '<polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/>',
            'maximize' => '<path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/>',
            'user'     => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
            'info'     => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/>',
            'help-circle' => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
            'chevron-down' => '<polyline points="6 9 12 15 18 9"/>',
            'chevron-up'   => '<polyline points="18 15 12 9 6 15"/>',
            'briefcase'    => '<rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
            'video'        => '<polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/>',
            'play'         => '<polygon points="5 3 19 12 5 21 5 3"/>',
            'twitter', 'x' => '<path d="M4 4l11.733 16h4.267l-11.733-16z"/><path d="M4 20l6.768-6.768m2.464-2.464L20 4"/>',
            'telegram'     => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
            'whatsapp'     => '<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>',
            'linkedin'     => '<path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4v-7a6 6 0 0 1 6-6z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/>',
            'facebook'     => '<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/>',
            default    => '<circle cx="12" cy="12" r="9"/>',
        };

        return sprintf(
            '<svg class="%s" width="%d" height="%d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">%s</svg>',
            htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'),
            $size,
            $size,
            $paths
        );
    }

    /**
     * Render official crisp colored SVG cryptocurrency roundel badge for market tickers & checkout.
     */
    public static function cryptoLogo(string $coin, int $size = 22, string $extraClass = ''): string
    {
        $sym = strtoupper(trim($coin));
        $cls = trim('bp-crypto-logo ' . $extraClass);

        return match ($sym) {
            'BTC' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Bitcoin"><circle cx="16" cy="16" r="16" fill="#f7931a"/><path fill="#ffffff" fill-rule="evenodd" d="M22.8 13.5c.3-1.9-.9-2.9-2.5-3.6l.5-2.1-1.3-.3-.5 2c-.3-.1-.7-.2-1.1-.3l.5-2.1-1.3-.3-.5 2.1c-.3-.1-.6-.2-.9-.2l-1.8-.4-.3 1.4s1 .2.9.2c.5.1.7.4.8.7l-1 4.1c.1 0 .2.1.3.1l-.3-.1-1.4 5.7c-.1.3-.3.8-.8.6.1 0-.9-.2-.9-.2l-.6 1.5 1.7.4c.3.1.6.2 1 .3l-.5 2.1 1.3.3.5-2.1c.4.1.7.2 1.1.2l-.5 2.1 1.3.3.5-2.1c2.3.4 4 .2 4.7-1.8.6-1.6 0-2.5-1.1-3.1.8-.5 1.4-1.2 1.2-2.4zm-2.2 4.8c-.4 1.7-3.1.8-4 .6l.7-2.9c.9.2 3.7.7 3.3 2.3zm.4-4.8c-.4 1.5-2.6.7-3.3.6l.7-2.6c.7.2 3 .6 2.6 2z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'ETH' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Ethereum"><circle cx="16" cy="16" r="16" fill="#627eea"/><g fill="#ffffff" fill-rule="evenodd"><path d="M16 4l-.2.8v14.4l.2.2 6.7-4-6.7-11.4z" fill-opacity=".65"/><path d="M16 4L9.3 15.4l6.7 4V4z"/><path d="M16 20.4l-.1.2v7.1l.1.3 6.7-9.4-6.7 1.8z" fill-opacity=".65"/><path d="M16 28V20.4L9.3 18.6 16 28z"/><path d="M16 19.4l6.7-4-6.7-3v7z" fill-opacity=".25"/><path d="M9.3 15.4l6.7 4v-7l-6.7 3z" fill-opacity=".65"/></g></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'LTC' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Litecoin"><circle cx="16" cy="16" r="16" fill="#345d9d"/><path fill="#ffffff" fill-rule="evenodd" d="M11.6 18.1l.8-3.1 2.3-.9.9-3.4-2.3.9.7-2.6 2.3-.9 1.4-5.6h3.6l-1 4.2 2.3-.9-.7 2.6-2.3.9-.9 3.4 2.3-.9-.8 3.1-2.3.9-1.2 4.9h7.7l-.8 3.3H11.2l2.7-11-2.3.9z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'BCH' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Bitcoin Cash"><circle cx="16" cy="16" r="16" fill="#0ac18e"/><path fill="#ffffff" fill-rule="evenodd" d="M19.8 14.5c.3-1.6-.7-2.5-2.1-3.1l.4-1.8-1.1-.3-.4 1.7c-.3-.1-.6-.2-.9-.2l.4-1.8-1.1-.3-.4 1.8c-.3-.1-.5-.1-.8-.2l-1.5-.4-.3 1.2s.8.2.8.2c.4.1.6.3.7.6l-.8 3.4c.1 0 .2.1.2.1l-.2-.1-1.2 4.8c-.1.2-.2.6-.7.5 0 0-.8-.2-.8-.2l-.5 1.3 1.4.3c.3.1.5.2.8.2l-.4 1.8 1.1.3.4-1.8c.3.1.6.2.9.2l-.4 1.8 1.1.3.4-1.8c1.9.3 3.4.2 4-1.5.5-1.3 0-2.1-.9-2.6.7-.4 1.2-1 1-2zm-1.9 4c-.3 1.4-2.6.7-3.4.5l.6-2.4c.8.2 3.1.6 2.8 1.9zm.3-4c-.3 1.3-2.2.6-2.8.5l.5-2.2c.6.2 2.5.5 2.3 1.7z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'USDT-TRC20', 'USDT-ERC20', 'USDT' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Tether USDT"><circle cx="16" cy="16" r="16" fill="#26a17b"/><path fill="#ffffff" fill-rule="evenodd" d="M17.9 17.2c-.1 0-.6 0-1.9 0s-1.8 0-1.9 0c-3.8-.2-6.6-.9-6.6-1.7 0-.9 2.8-1.6 6.6-1.7v2.8c.1 0 .6 0 1.9 0s1.8 0 1.9 0v-2.8c3.8.2 6.6.9 6.6 1.7 0 .9-2.8 1.6-6.6 1.7zm0-4v-2.4h5.2V7.5H8.9v3.3h5.2v2.4c-4.3.2-7.5 1.1-7.5 2.3s3.2 2.1 7.5 2.3v7h3.8v-7c4.3-.2 7.5-1.1 7.5-2.3s-3.2-2.1-7.5-2.3z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'USDC' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="USD Coin"><circle cx="16" cy="16" r="16" fill="#2775ca"/><path fill="#ffffff" fill-rule="evenodd" d="M16 6a10 10 0 1 0 10 10A10 10 0 0 0 16 6zm0 2.2a7.8 7.8 0 1 1-7.8 7.8A7.8 7.8 0 0 1 16 8.2zm-1.1 3.2v1.2a3.7 3.7 0 0 0-2.3 1.1l1.1 1.1a2.3 2.3 0 0 1 1.2-.6c.7 0 1.2.4 1.2.9s-.4.8-1.5 1.1c-1.4.4-2.4 1-2.4 2.2a2.3 2.3 0 0 0 2.7 2.2v1.2h1.6v-1.2a3.7 3.7 0 0 0 2.4-1.2l-1.1-1.1a2.3 2.3 0 0 1-1.3.7c-.8 0-1.3-.4-1.3-.9s.4-.8 1.5-1.1c1.5-.4 2.4-1 2.4-2.2a2.3 2.3 0 0 0-2.6-2.2V11.4z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'SOL' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Solana"><circle cx="16" cy="16" r="16" fill="#000000"/><path fill="#00ffa3" d="M8 20.8h11.2l4.8-3.2H12.8L8 20.8zm4.8-6.4h11.2L19.2 11.2H8l4.8 3.2zm-4.8-6.4h11.2l4.8-3.2H12.8L8 8z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'TRX' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="TRON"><circle cx="16" cy="16" r="16" fill="#ef0027"/><path fill="#ffffff" d="M7 8l16 3-8 14L7 8zm2.4 2.2l5.6 10.3 5.4-9.8-11-.5zm6.5 1.7l3.8-.4-4.8 8.6 1-8.2z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'DOGE' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Dogecoin"><circle cx="16" cy="16" r="16" fill="#c2a633"/><path fill="#ffffff" fill-rule="evenodd" d="M11 8h5.2a8 8 0 0 1 5.8 2.4A7.8 7.8 0 0 1 24.5 16a7.8 7.8 0 0 1-2.5 5.6A8 8 0 0 1 16.2 24H11V8zm3.2 3.2v3.6h4.5v2.4h-4.5v3.6h2.5a4.8 4.8 0 0 0 3.5-1.4A4.8 4.8 0 0 0 21.3 16a4.8 4.8 0 0 0-1.1-3.2 4.8 4.8 0 0 0-3.5-1.6H14.2z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'XRP' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="XRP"><circle cx="16" cy="16" r="16" fill="#23292f"/><path fill="#ffffff" d="M22.8 7.5L16 14.3 9.2 7.5H6.5l8.1 8.1c.8.8 2 .8 2.8 0l8.1-8.1h-2.7zm-13.6 17l6.8-6.8 6.8 6.8h2.7l-8.1-8.1a1.98 1.98 0 0 0-2.8 0l-8.1 8.1h2.7z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'BNB', 'BNBBSC' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="BNB"><circle cx="16" cy="16" r="16" fill="#f3ba2f"/><path fill="#ffffff" d="M16 6.5l3.2 3.2-3.2 3.2-3.2-3.2L16 6.5zm-5.8 5.8l3.2 3.2-3.2 3.2-3.2-3.2 3.2-3.2zm11.6 0l3.2 3.2-3.2 3.2-3.2-3.2 3.2-3.2zM16 13.9l2.1 2.1-2.1 2.1-2.1-2.1 2.1-2.1zm0 4.8l3.2 3.2-3.2 3.2-3.2-3.2 3.2-3.2z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            'MATIC', 'POL' => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Polygon MATIC"><circle cx="16" cy="16" r="16" fill="#8247e5"/><path fill="#ffffff" d="M20.5 13.3c-.5-.3-1.1-.3-1.6 0l-3.2 1.8-2.1 1.2-3.2 1.8c-.5.3-1.1.3-1.6 0l-2.5-1.5c-.5-.3-.8-.8-.8-1.4s.3-1.1.8-1.4l2.5-1.5c.5-.3 1.1-.3 1.6 0l2.5 1.5c.5.3.8.8.8 1.4v2.4l2.1-1.2v-2.4c0-.6-.3-1.1-.8-1.4l-3.8-2.2c-.5-.3-1.1-.3-1.6 0l-3.8 2.2c-.5.3-.8.8-.8 1.4s.3 1.1.8 1.4l3.8 2.2c.5.3 1.1.3 1.6 0l3.2-1.8 2.1-1.2 3.2-1.8c.5-.3 1.1-.3 1.6 0l2.5 1.5c.5.3.8.8.8 1.4s-.3 1.1-.8 1.4l-2.5 1.5c-.5.3-1.1.3-1.6 0l-2.5-1.5c-.5-.3-.8-.8-.8-1.4v-2.4l-2.1 1.2v2.4c0 .6.3 1.1.8 1.4l3.8 2.2c.5.3 1.1.3 1.6 0l3.8-2.2c.5-.3.8-.8.8-1.4s-.3-1.1-.8-1.4l-3.8-2.2z"/></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size
            ),
            default => sprintf(
                '<svg class="%s" width="%d" height="%d" viewBox="0 0 32 32" fill="#10b981"><circle cx="16" cy="16" r="16" fill="#0f172a" stroke="#10b981" stroke-width="2"/><text x="16" y="21" font-size="12" font-weight="700" text-anchor="middle" fill="#10b981">%s</text></svg>',
                htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'), $size, $size, htmlspecialchars(substr($sym, 0, 3), ENT_QUOTES, 'UTF-8')
            ),
        };
    }
}
