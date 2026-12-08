{{-- Camera for the identity photo, used inside the photo pop-up on the borrow page.
     The photo stays in the browser; the server saves it when the patron confirms.
     Usage: @include('kiosk.partials.verification-capture', ['confirmFormId' => 'confirmForm']) --}}

<div>
    <p class="text-sm font-semibold text-paper">Identity Verification</p>
    <p class="mt-1 text-xs text-paper/60">Please look straight at the camera. This is required to continue.</p>
    <p class="mt-1 text-xs text-paper/60">If you wear a mask, please lower it for the photo. Glasses and head coverings are fine as long as your face is visible.</p>

    <div class="relative mt-3 rounded-md overflow-hidden bg-black aspect-[4/3]">
        <video id="verifyFeed" autoplay playsinline muted class="w-full h-full object-cover"></video>
        <canvas id="verifyCanvas" class="w-full h-full object-cover" style="display:none;"></canvas>

        <div id="verifyGuide" class="pointer-events-none absolute inset-0 flex items-center justify-center">
            <div class="border-4 border-dashed rounded-full" style="width:55%; aspect-ratio:3/4; border-color:#facc15;"></div>
        </div>
    </div>

    <p id="verifyStatus" class="mt-2 text-sm font-medium text-paper/80">Loading camera...</p>

    <button type="button" id="verifyManualBtn"
            style="display:none; margin-top:10px; width:100%; min-height:48px; border:none; border-radius:12px; background:#E4A72E; color:#16233E; font-size:16px; font-weight:700; cursor:pointer; touch-action:manipulation;">
        Take photo anyway
    </button>

    <input type="hidden" name="verification_image" id="verification_image" form="{{ $confirmFormId ?? 'confirmForm' }}">
    <input type="hidden" name="face_detected" id="verification_face_detected" value="1" form="{{ $confirmFormId ?? 'confirmForm' }}">
</div>

<script defer src="{{ asset('vendor/face-api/face-api.min.js') }}"></script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const WEIGHTS_URL = '{{ asset('vendor/face-api/weights') }}';
        const POLL_MS = 800;
        const EXTENDED_AFTER_MS = 4000;   // try the stronger detector after this long without a face
        const MANUAL_AFTER_MS = 12000;    // offer the "Take photo anyway" button after this long
        const LIBRARY_WAIT_MS = 8000;     // give up waiting for the face library after this long
        const USE_EXTENDED_DETECTOR = true; // set to false if the stronger detector is too slow on this PC
        const EXTENDED_MIN_FACE_SIZE = 80;  // pixels; a higher number is faster but misses smaller faces
        const NO_DETECTION_TEXT = 'Automatic face detection is not available. Please press the button to take your photo.';

        const video = document.getElementById('verifyFeed');
        const canvas = document.getElementById('verifyCanvas');
        const guide = document.getElementById('verifyGuide');
        const status = document.getElementById('verifyStatus');
        const manualBtn = document.getElementById('verifyManualBtn');
        const imageInput = document.getElementById('verification_image');
        const faceInput = document.getElementById('verification_face_detected');

        let models = 'loading';   // 'loading' | 'ready' | 'failed'
        let mtcnnReady = false;
        let active = false;       // true while the pop-up is open
        let captured = false;
        let detecting = false;
        let pollTimer = null;
        let startedAt = null;
        let stream = null;
        const libraryWaitStart = Date.now();

        function setStatus(text, ok) {
            status.textContent = text;
            status.className = 'mt-2 text-sm font-medium ' + (ok ? 'text-green-400' : 'text-paper/80');
        }

        function showManualButton() {
            manualBtn.style.display = 'block';
        }

        // ---- load the face detectors once, in the background ----
        function modelsFailed() {
            models = 'failed';
            if (active && stream && !captured) {
                setStatus(NO_DETECTION_TEXT);
                showManualButton();
            }
        }

        function modelsLoaded() {
            models = 'ready';
            if (active && stream && !captured) {
                setStatus('Position your face in the oval.');
                startPolling();
            }
            loadExtendedDetector();
        }

        function waitForFaceApi() {
            if (typeof faceapi === 'undefined') {
                if (Date.now() - libraryWaitStart > LIBRARY_WAIT_MS) {
                    modelsFailed();
                    return;
                }
                setTimeout(waitForFaceApi, 100);
                return;
            }

            faceapi.nets.tinyFaceDetector.loadFromUri(WEIGHTS_URL).then(modelsLoaded).catch(modelsFailed);
        }
        waitForFaceApi();

        function loadExtendedDetector() {
            if (!USE_EXTENDED_DETECTOR || !faceapi.nets.mtcnn) return;

            faceapi.nets.mtcnn.loadFromUri(WEIGHTS_URL)
                .then(() => { mtcnnReady = true; })
                .catch(() => { /* the fast detector and the button still work */ });
        }

        // ---- detection loop ----
        function startPolling() {
            if (pollTimer) clearInterval(pollTimer);

            pollTimer = setInterval(async () => {
                // Skip this tick while an earlier detection is still running
                if (!active || captured || detecting || models !== 'ready' || video.readyState < 2) return;

                if (startedAt === null) startedAt = Date.now();
                const waited = Date.now() - startedAt;

                if (waited >= EXTENDED_AFTER_MS) {
                    setStatus('Still looking for your face. Please lower your mask if you wear one.');
                }
                if (waited >= MANUAL_AFTER_MS) {
                    setStatus('Having trouble? You can take the photo yourself with the button below.');
                    showManualButton();
                }

                detecting = true;
                try {
                    let found = await faceapi.detectSingleFace(video, new faceapi.TinyFaceDetectorOptions());

                    if (!found && mtcnnReady && waited >= EXTENDED_AFTER_MS && !captured && active) {
                        found = await faceapi.detectSingleFace(video, new faceapi.MtcnnOptions({ minFaceSize: EXTENDED_MIN_FACE_SIZE }));
                    }

                    // Check again after the wait: the button, or closing the pop-up, may have happened meanwhile
                    if (found && !captured && active) {
                        takePhoto(true);
                    }
                } catch (e) {
                    // ignore a single failed detection tick, keep polling
                } finally {
                    detecting = false;
                }
            }, POLL_MS);
        }

        manualBtn.addEventListener('click', function () {
            if (captured || !active) return;

            if (video.readyState < 2) {
                setStatus('The camera is not ready yet. Please wait a moment and try again.');
                return;
            }

            takePhoto(false);
        });

        // Freeze the picture and keep it in the form. Nothing is uploaded here.
        function takePhoto(faceDetected) {
            captured = true;
            if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
            manualBtn.style.display = 'none';

            canvas.width = video.videoWidth;
            canvas.height = video.videoHeight;
            canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);

            video.style.display = 'none';
            canvas.style.display = 'block';
            guide.style.display = 'none';

            imageInput.value = canvas.toDataURL('image/jpeg', 0.85);
            faceInput.value = faceDetected ? '1' : '0';

            setStatus('\u2713 Identity photo captured.', true);
            document.dispatchEvent(new CustomEvent('verification-captured'));
        }

        // ---- open / close, called by the pop-up on the page ----
        function open() {
            active = true;
            captured = false;
            detecting = false;
            startedAt = null;
            imageInput.value = '';
            faceInput.value = '1';
            video.style.display = '';
            canvas.style.display = 'none';
            guide.style.display = '';
            manualBtn.style.display = 'none';
            setStatus('Loading camera...');

            navigator.mediaDevices.getUserMedia({ video: true })
                .then(function (s) {
                    if (!active) { s.getTracks().forEach(t => t.stop()); return; }
                    stream = s;
                    video.srcObject = s;

                    if (models === 'ready') {
                        setStatus('Position your face in the oval.');
                        startPolling();
                    } else if (models === 'failed') {
                        setStatus(NO_DETECTION_TEXT);
                        showManualButton();
                    }
                })
                .catch(function (err) { setStatus('Camera access denied: ' + err.message); });
        }

        function close() {
            active = false;
            if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
            if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; }
            video.srcObject = null;
            imageInput.value = '';
        }

        window.kioskPhoto = { open: open, close: close };
    });
</script>