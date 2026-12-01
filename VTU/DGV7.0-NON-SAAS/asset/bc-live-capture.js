'use strict';
// Camera-only UX, not proof of biometric liveness. No file-picker fallback.
document.querySelectorAll('[data-live-capture]').forEach(box => {
    const moving = box.dataset.liveCapture === 'video';
    const input = box.querySelector('input'), preview = box.querySelector('video'), image = box.querySelector('img');
    const stage = box.querySelector('[data-camera-stage]');
    const overlay = box.querySelector('[data-face-overlay]');
    const oval = box.querySelector('[data-face-oval]');
    const pill = box.querySelector('[data-prompt-pill]');
    const micBar = box.querySelector('[data-mic-bar]');
    const mouthBadge = box.querySelector('[data-mouth-badge]');
    const start = box.querySelector('[data-camera-start]'), shot = box.querySelector('[data-camera-shot]');
    const reset = box.querySelector('[data-camera-reset]'), status = box.querySelector('[role=status]');
    let stream, recorder, timer, countdownTimer, detectTimer, micRaf, audioCtx, speechRec, url, generation = 0, busy = false;
    let goodFrames = 0, spokeDetected = false, peakMic = 0, speechFrames = 0, noiseFloor = 0, noiseSamples = 0;
    let mouthOpenedDetected = false, mouthFrames = 0, faceEverSeen = false, saidHiDetected = false;
    let minOpenRows = 99, maxOpenRows = 0, minDarkRatio = 1, maxDarkRatio = 0, peakMouthMotion = 0, prevMouthLuma = null;
    let recStartAt = 0, firstChunkAt = 0;

    const hasPixelInspect = () => {
        try {
            const c = document.createElement('canvas');
            const ctx = c.getContext && c.getContext('2d');
            return !!(ctx && typeof ctx.getImageData === 'function');
        } catch (e) { return false; }
    };

    const resetLivenessState = () => {
        goodFrames = 0; spokeDetected = false; peakMic = 0; speechFrames = 0; noiseFloor = 0; noiseSamples = 0;
        mouthOpenedDetected = false; mouthFrames = 0; faceEverSeen = false; saidHiDetected = false;
        minOpenRows = 99; maxOpenRows = 0; minDarkRatio = 1; maxDarkRatio = 0; peakMouthMotion = 0; prevMouthLuma = null;
        recStartAt = 0; firstChunkAt = 0;
    };

    const stopMonitors = () => {
        clearInterval(detectTimer); detectTimer = null;
        clearInterval(countdownTimer); countdownTimer = null;
        if (micRaf) {
            if (typeof window.cancelAnimationFrame === 'function') window.cancelAnimationFrame(micRaf);
            else clearTimeout(micRaf);
            micRaf = null;
        }
        if (audioCtx) { try { audioCtx.close(); } catch (e) {} audioCtx = null; }
        if (speechRec) { try { speechRec.stop(); } catch (e) {} speechRec = null; }
        if (overlay) overlay.hidden = true;
        if (oval) oval.style.borderColor = 'rgba(255,255,255,0.85)';
        if (micBar) micBar.style.width = '8%';
        if (mouthBadge) { mouthBadge.textContent = 'Mouth: waiting'; mouthBadge.style.color = '#fbbf24'; }
    };

    const stopTracks = () => {
        stopMonitors();
        if (stream) stream.getTracks().forEach(t => t.stop());
        stream = null; preview.srcObject = null;
    };

    const stop = () => {
        clearTimeout(timer);
        if (recorder && recorder.state !== 'inactive') {
            recorder.stop();
        } else {
            stopTracks();
        }
    };

    const clear = () => {
        generation++; clearTimeout(timer);
        if (recorder && recorder.state !== 'inactive') {
            try { recorder.stop(); } catch (e) {}
        }
        stopTracks(); input.value = ''; busy = false; resetLivenessState();
        if (url) { URL.revokeObjectURL(url); url = null; }
        if (stage) stage.hidden = true;
        image.hidden = preview.hidden = true; preview.removeAttribute('src'); preview.controls = false;
        start.hidden = false; reset.hidden = true; if (shot) shot.hidden = true;
    };

    const attach = (blob, ext) => {
        const max = moving ? 3 * 1024 * 1024 : 512 * 1024;
        if (!blob || !blob.size || blob.size > max) throw new Error(moving ? 'Video too large or empty.' : 'Photo too large or empty.');
        const dt = new DataTransfer(); dt.items.add(new File([blob], 'camera.' + ext, {type:blob.type})); input.files = dt.files;
        url = URL.createObjectURL(blob);
        if (moving) {
            if (stage) stage.hidden = false;
            preview.src = url; preview.controls = true; preview.muted = false; preview.autoplay = false; preview.hidden = false;
        } else {
            if (stage) stage.hidden = true;
            image.src = url; image.hidden = false; preview.hidden = true;
        }
        busy = false; reset.hidden = false;
        const extra = moving
            ? ((mouthOpenedDetected ? ' Mouth open detected.' : '') + (spokeDetected ? (saidHiDetected ? ' "HI" voice detected.' : ' Audio voice detected.') : ''))
            : '';
        status.textContent = 'Captured (' + Math.ceil(blob.size / 1024) + ' KB).' + extra + ' Review, retake if needed, then submit for review.';
        box.dispatchEvent(new CustomEvent('bc:capture-complete', {
            bubbles: true,
            detail: { kind: moving ? 'video' : 'photo', name: input.name || '', file: input.files[0] || null }
        }));
    };

    const fail = error => {
        clear();
        status.textContent = (error && error.message ? error.message + ' ' : '') + 'Use a supported camera-enabled browser over HTTPS. Gallery uploads are not accepted here.';
    };

    // Real-browser frame quality & face-in-oval checker (gracefully no-ops in headless JSDOM mocks)
    const inspectFrameQuality = async (videoEl) => {
        if (!hasPixelInspect() || !videoEl.videoWidth || !videoEl.videoHeight) return { ok: true, reason: '', faceBox: null };
        try {
            let faceBox = null;
            if (typeof window.FaceDetector === 'function') {
                const detector = new window.FaceDetector({ fastMode: true, maxDetectedFaces: 2 });
                const faces = await detector.detect(videoEl);
                if (!faces || faces.length === 0) return { ok: false, reason: 'No face detected — position your face inside the oval.', faceBox: null };
                if (faces.length > 1) return { ok: false, reason: 'Multiple faces detected — only one person should be in frame.', faceBox: null };
                const bb = faces[0].boundingBox;
                faceBox = bb;
                const cx = (bb.x + bb.width / 2) / videoEl.videoWidth;
                const cy = (bb.y + bb.height / 2) / videoEl.videoHeight;
                const sizeRatio = bb.width / videoEl.videoWidth;
                if (sizeRatio < 0.16) return { ok: false, reason: 'Move closer so your face fills the oval.', faceBox: null };
                if (cx < 0.22 || cx > 0.78 || cy < 0.18 || cy > 0.82) return { ok: false, reason: 'Center your face inside the oval.', faceBox: null };
            }

            const w = 64, h = 48;
            const c = document.createElement('canvas'); c.width = w; c.height = h;
            const ctx = c.getContext('2d');
            ctx.drawImage(videoEl, 0, 0, w, h);
            const d = ctx.getImageData(0, 0, w, h).data;

            let sum = 0, cnt = 0, edgeSum = 0, edgeCnt = 0;
            let bgSum = 0, bgCnt = 0, skinCnt = 0;
            for (let y = 0; y < h; y++) {
                for (let x = 0; x < w; x++) {
                    const idx = (y * w + x) * 4;
                    const r = d[idx], g = d[idx + 1], b = d[idx + 2];
                    const luma = 0.299 * r + 0.587 * g + 0.114 * b;
                    const nx = (x / w - 0.5) / 0.27;
                    const ny = (y / h - 0.48) / 0.36;
                    if (nx * nx + ny * ny <= 1.0) {
                        sum += luma; cnt++;
                        // Broad skin/face-tone + mid-tone foreground indicator
                        if (r > 45 && g > 30 && b > 20 && r >= b && Math.abs(r - g) < 95) skinCnt++;
                        if (x + 1 < w) {
                            const idx2 = (y * w + (x + 1)) * 4;
                            const l2 = 0.299 * d[idx2] + 0.587 * d[idx2 + 1] + 0.114 * d[idx2 + 2];
                            edgeSum += Math.abs(luma - l2); edgeCnt++;
                        }
                    } else {
                        bgSum += luma; bgCnt++;
                    }
                }
            }
            const mean = cnt ? sum / cnt : 0;
            const edge = edgeCnt ? edgeSum / edgeCnt : 0;
            const bgMean = bgCnt ? bgSum / bgCnt : mean;
            const skinRatio = cnt ? skinCnt / cnt : 0;

            if (mean < 42) return { ok: false, reason: 'Too dark — move to a brighter area and try again.', faceBox };
            if (mean > 236) return { ok: false, reason: 'Too bright / washed out — avoid direct glare behind or on you.', faceBox };
            if (edge < 6.0) return { ok: false, reason: 'Image too blurry or camera covered — hold steady and try again.', faceBox };
            if (typeof window.FaceDetector !== 'function' && skinRatio < 0.14 && Math.abs(mean - bgMean) < 6) {
                return { ok: false, reason: 'Face not clearly framed — look directly into the center oval.', faceBox };
            }
            return { ok: true, reason: '', faceBox };
        } catch (e) {
            return { ok: true, reason: '', faceBox: null };
        }
    };

    // Inspect mouth-region aperture and lip motion during live "HI" video recording
    const inspectMouthOpening = (videoEl, faceBox) => {
        if (!hasPixelInspect() || !videoEl.videoWidth || !videoEl.videoHeight) return { mouthOpenNow: true };
        try {
            const vw = videoEl.videoWidth, vh = videoEl.videoHeight;
            let sx, sy, sw, sh;
            if (faceBox && faceBox.width > 0 && faceBox.height > 0) {
                sx = Math.max(0, faceBox.x + faceBox.width * 0.25);
                sy = Math.max(0, faceBox.y + faceBox.height * 0.60);
                sw = Math.min(vw - sx, faceBox.width * 0.50);
                sh = Math.min(vh - sy, faceBox.height * 0.28);
            } else {
                sx = vw * 0.36;
                sy = vh * 0.50;
                sw = vw * 0.28;
                sh = vh * 0.22;
            }
            if (sw < 12 || sh < 8) return { mouthOpenNow: false };

            const mw = 24, mh = 18;
            const c = document.createElement('canvas'); c.width = mw; c.height = mh;
            const ctx = c.getContext('2d');
            ctx.drawImage(videoEl, sx, sy, sw, sh, 0, 0, mw, mh);
            const d = ctx.getImageData(0, 0, mw, mh).data;

            const luma = new Float32Array(mw * mh);
            const sorted = [];
            for (let i = 0; i < mw * mh; i++) {
                const idx = i * 4;
                const l = 0.299 * d[idx] + 0.587 * d[idx + 1] + 0.114 * d[idx + 2];
                luma[i] = l;
                sorted.push(l);
            }
            sorted.sort((a, b) => a - b);
            const refLuma = sorted[Math.floor(sorted.length * 0.78)] || 0;
            if (refLuma < 25) return { mouthOpenNow: false };

            const darkThreshold = refLuma * 0.56;
            let darkCount = 0, openRows = 0;
            const xStart = 4, xEnd = 20, yStart = 3, yEnd = 15;
            for (let y = yStart; y < yEnd; y++) {
                let rowDark = 0;
                for (let x = xStart; x < xEnd; x++) {
                    if (luma[y * mw + x] < darkThreshold) {
                        darkCount++;
                        rowDark++;
                    }
                }
                if (rowDark >= 3) openRows++;
            }
            const darkRatio = darkCount / ((xEnd - xStart) * (yEnd - yStart));

            let motion = 0;
            if (prevMouthLuma && prevMouthLuma.length === luma.length) {
                let diff = 0;
                for (let i = 0; i < luma.length; i++) diff += Math.abs(luma[i] - prevMouthLuma[i]);
                motion = diff / luma.length;
            }
            prevMouthLuma = luma;

            mouthFrames++;
            if (openRows < minOpenRows) minOpenRows = openRows;
            if (openRows > maxOpenRows) maxOpenRows = openRows;
            if (darkRatio < minDarkRatio) minDarkRatio = darkRatio;
            if (darkRatio > maxDarkRatio) maxDarkRatio = darkRatio;
            if (motion > peakMouthMotion) peakMouthMotion = motion;

            if (mouthFrames >= 3 && peakMouthMotion >= 3.5 && (
                (maxOpenRows - minOpenRows >= 2) ||
                (maxDarkRatio - minDarkRatio >= 0.045 && maxOpenRows >= 2) ||
                (maxOpenRows >= 3 && peakMouthMotion >= 4.2)
            )) {
                mouthOpenedDetected = true;
            }
            return { mouthOpenNow: openRows >= 2 };
        } catch (e) {
            return { mouthOpenNow: false };
        }
    };

    const capturePhoto = (autoTriggered) => {
        const epoch = generation, w = preview.videoWidth, h = preview.videoHeight;
        if (!w || !h) { status.textContent = 'Camera is still starting. Try again.'; return; }

        const finishCapture = () => {
            const renderAndEncode = (maxDim, qualities, idx) => {
                const scale = Math.min(1, maxDim / Math.max(w, h)), canvas = document.createElement('canvas');
                canvas.width = Math.round(w * scale); canvas.height = Math.round(h * scale);
                canvas.getContext('2d').drawImage(preview, 0, 0, canvas.width, canvas.height);
                canvas.toBlob(blob => {
                    if (epoch !== generation) return;
                    if (blob && blob.size > 512 * 1024) {
                        if (idx + 1 < qualities.length) { renderAndEncode(maxDim, qualities, idx + 1); return; }
                        if (maxDim > 640) { renderAndEncode(640, [0.68, 0.52, 0.38], 0); return; }
                    }
                    stopTracks();
                    try { attach(blob, 'jpg'); } catch (e) { fail(e); }
                }, 'image/jpeg', qualities[idx]);
            };
            if (shot) shot.hidden = true;
            renderAndEncode(960, [0.78, 0.62, 0.48, 0.35], 0);
        };

        if (!autoTriggered && hasPixelInspect()) {
            inspectFrameQuality(preview).then(res => {
                if (epoch !== generation) return;
                if (!res.ok) {
                    goodFrames = 0;
                    if (oval) oval.style.borderColor = '#f59e0b';
                    if (pill) pill.textContent = res.reason;
                    status.textContent = 'Face was not well captured: ' + res.reason + ' Please try again.';
                    return;
                }
                finishCapture();
            });
            return;
        }
        finishCapture();
    };

    const startMicMeter = (s) => {
        try {
            const AC = window.AudioContext || window.webkitAudioContext;
            if (!AC || !s.getAudioTracks || !s.getAudioTracks().length) return;
            audioCtx = new AC();
            const src = audioCtx.createMediaStreamSource(s);
            const analyser = audioCtx.createAnalyser();
            analyser.fftSize = 256;
            src.connect(analyser);
            const buf = new Uint8Array(analyser.frequencyBinCount);
            const tickMic = () => {
                if (!audioCtx) return;
                analyser.getByteTimeDomainData(buf);
                let maxDev = 0;
                for (let i = 0; i < buf.length; i++) {
                    const dev = Math.abs(buf[i] - 128);
                    if (dev > maxDev) maxDev = dev;
                }
                if (noiseSamples < 6) {
                    noiseFloor = noiseSamples === 0 ? maxDev : Math.min(12, (noiseFloor * noiseSamples + maxDev) / (noiseSamples + 1));
                    noiseSamples++;
                }
                if (maxDev > peakMic) peakMic = maxDev;
                const thresh = Math.max(6, Math.round(noiseFloor + 3.5));
                if (maxDev >= thresh) speechFrames++;
                if ((speechFrames >= 3 && peakMic >= 7) || (speechFrames >= 2 && peakMic >= 14)) {
                    spokeDetected = true;
                }
                if (micBar) {
                    const pct = Math.min(100, Math.max(8, Math.round((maxDev / 48) * 100)));
                    micBar.style.width = pct + '%';
                    micBar.style.background = spokeDetected ? '#10b981' : '#f59e0b';
                }
                micRaf = typeof window.requestAnimationFrame === 'function'
                    ? window.requestAnimationFrame(tickMic)
                    : setTimeout(tickMic, 16);
            };
            micRaf = typeof window.requestAnimationFrame === 'function'
                ? window.requestAnimationFrame(tickMic)
                : setTimeout(tickMic, 16);
        } catch (e) {}

        // Optional Web Speech API confirmation for "HI" (non-blocking helper)
        try {
            const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
            if (SR) {
                speechRec = new SR();
                speechRec.lang = 'en-US';
                speechRec.interimResults = true;
                speechRec.maxAlternatives = 3;
                speechRec.onresult = (ev) => {
                    for (let i = ev.resultIndex; i < ev.results.length; i++) {
                        for (let j = 0; j < ev.results[i].length; j++) {
                            const t = String(ev.results[i][j].transcript || '').trim();
                            if (/\b(hi|high|hey|hello|hai|eye)\b/i.test(t)) {
                                saidHiDetected = true;
                                spokeDetected = true;
                            }
                        }
                    }
                };
                speechRec.onerror = () => {};
                speechRec.start();
            }
        } catch (e) {}
    };

    const openStream = async () => {
        const attempts = [
            moving
                ? {video:{facingMode:{ideal:'user'},width:{ideal:480,max:960},height:{ideal:360,max:720},frameRate:{ideal:15,max:15}},audio:true}
                : {video:{facingMode:{ideal:'user'},width:{ideal:640,max:960},height:{ideal:480,max:960},frameRate:{ideal:15,max:20}},audio:false},
            {video:{facingMode:{ideal:'user'}},audio:moving},
            {video:true,audio:moving}
        ];
        let lastErr;
        for (let i = 0; i < attempts.length; i++) {
            try {
                return await navigator.mediaDevices.getUserMedia(attempts[i]);
            } catch (err) {
                lastErr = err;
                const msg = (err && err.message) ? String(err.message) : '';
                if ((err && (err.name === 'NotAllowedError' || err.name === 'SecurityError')) || /permission|denied/i.test(msg)) {
                    throw err;
                }
            }
        }
        throw lastErr;
    };

    start.addEventListener('click', async () => {
        clear(); const epoch = generation; busy = true; start.hidden = true;
        try {
            if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) throw new Error('Live camera is unavailable.');
            if (moving && !window.MediaRecorder) throw new Error('Live recording is unsupported.');
            const s = await openStream();
            if (epoch !== generation) { s.getTracks().forEach(t => t.stop()); return; }
            stream = s;
            if (stage) stage.hidden = false;
            if (overlay) overlay.hidden = false;
            preview.autoplay = true; preview.muted = true; preview.playsInline = true; preview.setAttribute('playsinline', '');
            preview.srcObject = s; preview.hidden = false; await preview.play();
            if (epoch !== generation) return;
            reset.hidden = false;

            if (!moving) {
                if (shot) shot.hidden = false;
                status.textContent = 'Center your face inside the oval — auto-capturing once clear...';
                if (hasPixelInspect()) {
                    let checking = false;
                    detectTimer = setInterval(async () => {
                        if (epoch !== generation || !busy || checking) return;
                        checking = true;
                        const res = await inspectFrameQuality(preview);
                        checking = false;
                        if (epoch !== generation || !busy) return;
                        if (res.ok) {
                            goodFrames++;
                            if (oval) oval.style.borderColor = '#10b981';
                            if (pill) pill.textContent = goodFrames >= 2 ? 'Great! Hold steady — capturing...' : 'Face aligned — hold still...';
                            if (goodFrames >= 3) {
                                stopMonitors();
                                capturePhoto(true);
                            }
                        } else {
                            goodFrames = 0;
                            if (oval) oval.style.borderColor = '#f59e0b';
                            if (pill) pill.textContent = res.reason;
                            status.textContent = res.reason;
                        }
                    }, 260);
                }
                return;
            }

            // Guided "Open mouth & say the word HI" live video + audio recorder
            startMicMeter(s);
            const candidates = [
                'video/webm;codecs=vp8,opus',
                'video/webm;codecs=vp9,opus',
                'video/webm',
                'video/mp4;codecs=avc1,mp4a.40.2',
                'video/mp4'
            ];
            const mime = candidates.find(t => MediaRecorder.isTypeSupported(t));
            if (!mime) throw new Error('No supported recording format.');
            const chunks = []; let total = 0, oversized = false;
            try {
                recorder = new MediaRecorder(s, { mimeType: mime, videoBitsPerSecond: 500000, audioBitsPerSecond: 32000 });
            } catch (errOpts) {
                recorder = new MediaRecorder(s);
            }
            recorder.onstart = () => {
                if (epoch === generation && !firstChunkAt) recStartAt = Date.now();
            };
            recorder.ondataavailable = e => {
                if (!e.data || !e.data.size) return;
                if (!firstChunkAt) firstChunkAt = Date.now();
                if (total + e.data.size > 3 * 1024 * 1024) {
                    oversized = true;
                    stop();
                    return;
                }
                total += e.data.size;
                chunks.push(e.data);
                if (total >= 2600 * 1024 && (Date.now() - recStartAt) >= 1500) {
                    stop();
                }
            };
            recorder.onerror = () => { if (epoch === generation) fail(new Error('Recording failed.')); };
            recorder.onstop = () => {
                if (epoch !== generation) { stopTracks(); return; }
                clearTimeout(timer);
                const recElapsed = recStartAt > 0 ? (Date.now() - recStartAt) : 0;
                const realCamera = hasPixelInspect() && preview.videoWidth > 0;
                const hadFace = faceEverSeen, hadMouth = mouthOpenedDetected, hadVoice = spokeDetected, hadFrames = mouthFrames;
                stopTracks();
                try {
                    if (oversized) throw new Error('Video too large.');
                    if (realCamera && recStartAt > 0 && recElapsed < 1000) {
                        throw new Error('Video recording was too short (' + (recElapsed / 1000).toFixed(1) + 's). Hold steady for at least 3 seconds and say "HI".');
                    }
                    if (realCamera && hadFrames >= 3) {
                        if (!hadFace) throw new Error('Face was not clearly visible inside the oval. Center your face and try again.');
                        if (!hadMouth && !hadVoice) throw new Error('Please open your mouth clearly and say "HI" aloud while looking at the camera.');
                        if (!hadMouth) throw new Error('Mouth opening not detected — open your mouth clearly as you say "HI".');
                        if (!hadVoice) throw new Error('No voice detected — please speak clearly and say "HI" aloud into your microphone.');
                    }
                    const resolvedType = (recorder && recorder.mimeType ? recorder.mimeType : mime).split(';')[0] || 'video/webm';
                    attach(new Blob(chunks, { type: resolvedType }), resolvedType.includes('mp4') ? 'mp4' : 'webm');
                } catch (e) { fail(e); }
            };

            recStartAt = Date.now();
            recorder.start(250);

            let secsLeft = 4;
            let lastFaceWarn = '';
            const updateRecLabel = () => {
                let msg;
                if (mouthOpenedDetected && spokeDetected) {
                    msg = saidHiDetected
                        ? 'Great! "HI" & mouth movement confirmed — finishing...'
                        : 'Mouth & voice confirmed — finishing recording...';
                } else if (lastFaceWarn) {
                    msg = lastFaceWarn;
                } else if (spokeDetected && !mouthOpenedDetected) {
                    msg = 'Recording (' + secsLeft + 's): Open your mouth clearly as you say "HI"!';
                } else if (mouthOpenedDetected && !spokeDetected) {
                    msg = 'Recording (' + secsLeft + 's): Mouth open! Now say "HI" aloud!';
                } else {
                    msg = 'Recording (' + secsLeft + 's): Open your mouth & say "HI" aloud!';
                }
                if (pill) pill.textContent = msg;
                if (oval) {
                    oval.style.borderColor = (mouthOpenedDetected && spokeDetected)
                        ? '#10b981'
                        : (lastFaceWarn ? '#f59e0b' : '#38bdf8');
                }
                if (mouthBadge) {
                    mouthBadge.textContent = mouthOpenedDetected ? 'Mouth: open ✓' : 'Mouth: open to say HI';
                    mouthBadge.style.color = mouthOpenedDetected ? '#34d399' : '#fbbf24';
                }
                status.textContent = msg;
            };
            updateRecLabel();

            if (hasPixelInspect()) {
                let vChecking = false;
                detectTimer = setInterval(async () => {
                    if (epoch !== generation || !busy || vChecking) return;
                    vChecking = true;
                    const faceRes = await inspectFrameQuality(preview);
                    if (faceRes.ok) {
                        faceEverSeen = true;
                        lastFaceWarn = '';
                    } else {
                        lastFaceWarn = faceRes.reason;
                    }
                    inspectMouthOpening(preview, faceRes.faceBox);
                    vChecking = false;
                    if (epoch === generation && busy) updateRecLabel();
                }, 130);
            }

            countdownTimer = setInterval(() => {
                const elapsed = Date.now() - recStartAt;
                const targetTotal = (mouthOpenedDetected && spokeDetected) ? 4200 : 6000;
                secsLeft = Math.max(1, Math.ceil((targetTotal - elapsed) / 1000));
                updateRecLabel();
            }, 500);

            const scheduleStopCheck = (delay) => {
                timer = setTimeout(() => {
                    if (epoch !== generation || !busy) return;
                    if (!hasPixelInspect() || !preview.videoWidth) {
                        stop();
                        return;
                    }
                    const elapsed = Date.now() - recStartAt;
                    if (elapsed < 3200) {
                        scheduleStopCheck(250);
                        return;
                    }
                    if ((mouthOpenedDetected && spokeDetected) || elapsed >= 6000) {
                        stop();
                        return;
                    }
                    scheduleStopCheck(250);
                }, delay);
            };
            scheduleStopCheck(4200);
        } catch (e) { if (epoch === generation) fail(e); }
    });

    if (shot) shot.addEventListener('click', () => capturePhoto(false));
    reset.addEventListener('click', clear);
    box.closest('form')?.addEventListener('submit', e => {
        if (busy) { e.preventDefault(); status.textContent = 'Finish or cancel the camera capture before submitting.'; return; }
        const form = box.closest('form');
        const inputs = form ? Array.from(form.querySelectorAll('input[type="file"]')) : [];
        if (inputs.length && inputs.every(inp => !inp.files || !inp.files.length)) {
            e.preventDefault();
            status.textContent = moving ? 'Record your live video (or select a document above) before submitting.' : 'Take a live photo (or select a document) before submitting.';
        }
    });
    window.addEventListener('pagehide', clear);
    document.addEventListener('visibilitychange', () => { if (document.hidden && busy) { clear(); status.textContent = 'Capture cancelled when the page was hidden. Please retake.'; } });
});
