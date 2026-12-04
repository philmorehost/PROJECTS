/**
 * PayHub Client-Side Pre-Upload Antivirus / Antimalware Shield + System Fingerprint Correlator.
 * Inspects selected KYC & portal files locally in browser RAM via FileReader/ArrayBuffer
 * BEFORE a single byte is ever transmitted to the server.
 */
(function () {
    'use strict';

    // 1. Deterministic multi-signal hardware & storage device correlator (synced 1:1 with payhub_render_head_device_guard)
    async function computeDeviceTraitCookie() {
        try {
            if (window.__phHwSig && typeof window.__phHwSig === 'string') {
                return;
            }
            var t = [];
            try {
                var s = window.screen || {};
                t.push([s.width || 0, s.height || 0, s.colorDepth || 0, window.devicePixelRatio || 1].join('x'));
                t.push(Intl && Intl.DateTimeFormat ? (Intl.DateTimeFormat().resolvedOptions().timeZone || '') : '');
                t.push(String(navigator.hardwareConcurrency || 0));
                t.push(String(navigator.deviceMemory || 0));
                t.push(String(navigator.platform || ''));
                t.push(String(navigator.maxTouchPoints || 0));
                var canvas = document.createElement('canvas');
                var gl = canvas.getContext('webgl') || canvas.getContext('experimental-webgl');
                if (gl) {
                    var dbg = gl.getExtension('WEBGL_debug_renderer_info');
                    t.push(dbg
                        ? String(gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL) || '') + '~' + String(gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL) || '')
                        : String(gl.getParameter(gl.RENDERER) || ''));
                }
                var c2 = document.createElement('canvas');
                c2.width = 120;
                c2.height = 28;
                var ctx = c2.getContext('2d');
                if (ctx) {
                    ctx.textBaseline = 'top';
                    ctx.font = '13px Arial';
                    ctx.fillStyle = '#f60';
                    ctx.fillRect(10, 1, 42, 18);
                    ctx.fillStyle = '#069';
                    ctx.fillText('PH-Dev-v2', 2, 4);
                    t.push(c2.toDataURL().slice(-48));
                }
            } catch (e) {}

            var rawTraits = t.join('|');
            var secureAttr = location.protocol === 'https:' ? '; Secure' : '';

            var lsVal = '';
            try { lsVal = localStorage.getItem('__ph_ls_id') || ''; } catch (e) {}
            if (!/^[a-f0-9]{32}$/.test(lsVal) && window.crypto && window.crypto.getRandomValues) {
                var arr = new Uint8Array(16);
                window.crypto.getRandomValues(arr);
                lsVal = Array.from(arr).map(function (b) { return b.toString(16).padStart(2, '0'); }).join('');
                try { localStorage.setItem('__ph_ls_id', lsVal); } catch (e) {}
            }
            if (/^[a-f0-9]{32}$/.test(lsVal)) {
                document.cookie = '__ph_ls=' + lsVal + '; Path=/; Max-Age=31536000; SameSite=Lax' + secureAttr;
            }

            if (window.crypto && window.crypto.subtle && window.TextEncoder) {
                var digest = await window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(rawTraits));
                var hex = Array.from(new Uint8Array(digest)).map(function (b) {
                    return b.toString(16).padStart(2, '0');
                }).join('').slice(0, 48);
                window.__phHwSig = hex;
                document.cookie = '__ph_hw=' + hex + '; Path=/; Max-Age=31536000; SameSite=Lax' + secureAttr;
            }
        } catch (err) {}
    }

    computeDeviceTraitCookie();

    // 2. Client-Side Pre-Upload Antivirus & Binary Signature Scanner
    var MAX_DEFAULT_BYTES = 5 * 1024 * 1024; // 5 MB
    var BLOCKED_EXT_REGEX = /\.(php\d*|phtml|phar|inc|cgi|pl|py|rb|sh|bash|bat|cmd|ps1|vbs|js|jse|wsf|wsh|exe|dll|scr|msi|com|cpl|hta|jar|war|asp|aspx|cer|asa|jsp|jspx|htaccess|svg|svgz|html|htm|xhtml|swf)(\.|$)/i;

    function bytesStartWith(u8, seq) {
        if (u8.length < seq.length) return false;
        for (var i = 0; i < seq.length; i++) {
            if (u8[i] !== seq[i]) return false;
        }
        return true;
    }

    function decodeLatin1(u8, maxLen) {
        var limit = Math.min(u8.length, maxLen || u8.length);
        var chunks = [];
        var step = 32768;
        for (var i = 0; i < limit; i += step) {
            var sub = u8.subarray(i, Math.min(i + step, limit));
            chunks.push(String.fromCharCode.apply(null, sub));
        }
        return chunks.join('');
    }

    function detectMagicFormat(u8) {
        if (bytesStartWith(u8, [0xFF, 0xD8, 0xFF])) return 'image/jpeg';
        if (bytesStartWith(u8, [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A])) return 'image/png';
        if (u8.length >= 12 && bytesStartWith(u8, [0x52, 0x49, 0x46, 0x46]) &&
            u8[8] === 0x57 && u8[9] === 0x45 && u8[10] === 0x42 && u8[11] === 0x50) {
            return 'image/webp';
        }
        if (bytesStartWith(u8, [0x25, 0x50, 0x44, 0x46, 0x2D])) return 'application/pdf';
        return '';
    }

    function detectBlockedBinaryHeader(u8) {
        if (bytesStartWith(u8, [0x4D, 0x5A])) return 'WIN32_PE_EXECUTABLE (.exe/.dll)';
        if (bytesStartWith(u8, [0x7F, 0x45, 0x4C, 0x46])) return 'LINUX_ELF_EXECUTABLE';
        if (bytesStartWith(u8, [0xFE, 0xED, 0xFA, 0xCE]) || bytesStartWith(u8, [0xFE, 0xED, 0xFA, 0xCF]) ||
            bytesStartWith(u8, [0xCE, 0xFA, 0xED, 0xFE]) || bytesStartWith(u8, [0xCF, 0xFA, 0xED, 0xFE])) {
            return 'MACHO_EXECUTABLE';
        }
        if (bytesStartWith(u8, [0x50, 0x4B, 0x03, 0x04])) return 'ZIP_OR_MACRO_ARCHIVE';
        if (bytesStartWith(u8, [0x52, 0x61, 0x72, 0x21])) return 'RAR_ARCHIVE';
        if (bytesStartWith(u8, [0x37, 0x7A, 0xBC, 0xAF])) return '7Z_ARCHIVE';
        if (bytesStartWith(u8, [0xCA, 0xFE, 0xBA, 0xBE])) return 'JAVA_CLASS_BYTECODE';
        if (bytesStartWith(u8, [0x23, 0x21, 0x2F])) return 'SHELL_SCRIPT_SHEBANG';
        return '';
    }

    function scanFileInBrowser(file, allowPdf) {
        return new Promise(function (resolve) {
            if (!file) {
                resolve({ clean: true });
                return;
            }
            if (file.size <= 0) {
                resolve({ clean: false, reason: 'Selected file is empty (0 bytes).' });
                return;
            }
            if (file.size > MAX_DEFAULT_BYTES) {
                resolve({ clean: false, reason: 'File exceeds maximum safe upload size of 5 MB.' });
                return;
            }
            if (BLOCKED_EXT_REGEX.test(file.name || '') || (file.name || '').indexOf('\0') !== -1) {
                resolve({ clean: false, reason: 'Pre-Upload Antivirus blocked executable or script filename (' + file.name + ').' });
                return;
            }

            var reader = new FileReader();
            reader.onerror = function () {
                resolve({ clean: false, reason: 'Could not inspect file locally for malware.' });
            };
            reader.onload = function (ev) {
                var u8 = new Uint8Array(ev.target.result);

                // 1. Block executable/archive headers immediately
                var badBin = detectBlockedBinaryHeader(u8);
                if (badBin) {
                    resolve({ clean: false, reason: 'Pre-Upload Antivirus blocked binary payload: ' + badBin + '.' });
                    return;
                }

                // 2. Enforce exact magic-byte alignment with permitted document types
                var realFmt = detectMagicFormat(u8);
                var allowed = allowPdf
                    ? ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']
                    : ['image/jpeg', 'image/png', 'image/webp'];
                if (!realFmt || allowed.indexOf(realFmt) === -1) {
                    resolve({
                        clean: false,
                        reason: 'Pre-Upload Antivirus rejected unsupported or spoofed file header. Allowed formats: JPG, PNG, WEBP' + (allowPdf ? ', PDF.' : '.')
                    });
                    return;
                }

                // 3. Full byte-stream signature inspection in browser memory
                var textView = decodeLatin1(u8);

                if (textView.indexOf('X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*') !== -1) {
                    resolve({ clean: false, reason: 'Pre-Upload Antivirus blocked EICAR test virus before upload!' });
                    return;
                }

                if (/<\?(?:php|=)/i.test(textView) ||
                    /<script\b[^>]*>/i.test(textView) ||
                    /__HALT_COMPILER\s*\(/i.test(textView) ||
                    /\b(?:eval|passthru|shell_exec|proc_open|pcntl_exec)\s*\(/i.test(textView) ||
                    /\b(?:WScript\.Shell|powershell(?:\.exe)?\s+-(?:enc|e|nop)|cmd\.exe\s+\/c)\b/i.test(textView) ||
                    textView.indexOf('TVqQAAMAAAAEAAAA') !== -1) {
                    resolve({ clean: false, reason: 'Pre-Upload Antimalware blocked embedded script / trojan payload before upload!' });
                    return;
                }

                // Detect polyglot ZIP header hidden inside an image
                if (realFmt.indexOf('image/') === 0 && textView.indexOf('PK\x03\x04', 16) !== -1) {
                    resolve({ clean: false, reason: 'Pre-Upload Antimalware blocked a polyglot archive hidden inside an image!' });
                    return;
                }

                // 4. Deep PDF active-exploit inspection (including hex-escaped names)
                if (realFmt === 'application/pdf') {
                    var normPdf = textView.replace(/#([0-9A-Fa-f]{2})/g, function (_, hex) {
                        return String.fromCharCode(parseInt(hex, 16));
                    });
                    if (/\/\s*(?:JavaScript|JS|Launch|EmbeddedFiles?|OpenAction|AA|RichMedia|Flash|XFA|SubmitForm|ImportData)\b/i.test(normPdf)) {
                        resolve({
                            clean: false,
                            reason: 'Pre-Upload Antimalware blocked active JavaScript / auto-launch exploit inside PDF!'
                        });
                        return;
                    }
                }

                resolve({ clean: true, format: realFmt });
            };
            reader.readAsArrayBuffer(file);
        });
    }

    function showAvBanner(input, clean, message) {
        var existingId = input.getAttribute('data-av-status-id');
        var badge = existingId ? document.getElementById(existingId) : null;
        if (!badge) {
            badge = document.createElement('div');
            var uid = 'ph-av-' + Math.random().toString(36).slice(2, 9);
            badge.id = uid;
            input.setAttribute('data-av-status-id', uid);
            input.insertAdjacentElement('afterend', badge);
        }
        if (clean) {
            badge.className = 'mt-2 px-3 py-2 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-bold flex items-center gap-2';
            badge.textContent = '✓ Pre-Upload Antivirus Verified Clean (' + message + ')';
        } else {
            badge.className = 'mt-2 px-3 py-2.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-bold flex items-center gap-2';
            badge.textContent = '⛔ Threat Blocked Locally (Not Sent to Server): ' + message;
        }
    }

    function bindFileInputs() {
        var inputs = document.querySelectorAll('input[type="file"]');
        inputs.forEach(function (input) {
            if (input.getAttribute('data-av-bound') === '1') return;
            input.setAttribute('data-av-bound', '1');

            input.addEventListener('change', async function () {
                if (!input.files || input.files.length === 0) return;
                var acceptAttr = (input.getAttribute('accept') || '').toLowerCase();
                var allowPdf = acceptAttr === '' || acceptAttr.indexOf('pdf') !== -1;

                for (var i = 0; i < input.files.length; i++) {
                    var f = input.files[i];
                    var res = await scanFileInBrowser(f, allowPdf);
                    if (!res.clean) {
                        input.value = '';
                        showAvBanner(input, false, res.reason);
                        return;
                    }
                    showAvBanner(input, true, f.name + ' • ' + res.format);
                }
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindFileInputs);
    } else {
        bindFileInputs();
    }
    document.addEventListener('payhub:page-load', bindFileInputs);
})();
