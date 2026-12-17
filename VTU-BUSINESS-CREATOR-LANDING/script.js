// Ensure the DOM is fully loaded before running script
document.addEventListener('DOMContentLoaded', () => {

    // Service Worker Registration
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw.js')
                .then(registration => {
                    console.log('Service Worker registered with scope:', registration.scope);
                })
                .catch(error => {
                    console.error('Service Worker registration failed:', error);
                });
        });
    }

    // PWA Install Button Logic
    let deferredPrompt;
    const installBanner = document.getElementById('installBanner'); // The top-center popup banner (contains the selected button)
    const installButton = document.getElementById('installButton'); // The "INSTALL APP" button within the popup banner
    const downloadAppButtonHeader = document.getElementById('downloadAppButtonHeader'); // The button in the header
    const downloadAppButtonBody = document.getElementById('downloadAppButtonBody'); // The new button in the body

    // Function to apply styles and add click listener to an install button
    function setupInstallButton(buttonElement) {
        if (buttonElement) {
            // Apply orange background and rounded corners
            buttonElement.classList.remove('bg-blue-500', 'hover:bg-blue-700', 'focus:ring-blue-400');
            buttonElement.classList.add('bg-orange-500', 'hover:bg-orange-600', 'focus:ring-orange-400', 'rounded-full');

            // Add click listener
            buttonElement.addEventListener('click', async () => {
                if (deferredPrompt) {
                    // Hide all potential install UI elements
                    if (installBanner) installBanner.classList.add('hidden');
                    if (downloadAppButtonHeader) downloadAppButtonHeader.classList.add('hidden');
                    if (downloadAppButtonBody) downloadAppButtonBody.classList.add('hidden');

                    deferredPrompt.prompt(); // Show the browser's native install prompt
                    const { outcome } = await deferredPrompt.userChoice;
                    console.log(`User response to the install prompt: ${outcome}`);
                    deferredPrompt = null; // Prompt can only be used once
                }
            });
        }
    }

    // Setup both install buttons (the one in the header and the one in the body)
    setupInstallButton(downloadAppButtonHeader);
    setupInstallButton(downloadAppButtonBody);


    // This event fires when the browser determines the PWA is installable.
    window.addEventListener('beforeinstallprompt', (e) => {
        // Prevent Chrome from automatically showing the prompt.
        // This gives us full control to show it via our custom buttons.
        e.preventDefault();
        deferredPrompt = e; // Stash the event for later use.

        // Show the custom "Download App" buttons if not already installed.
        if (!window.matchMedia('(display-mode: standalone)').matches && !window.navigator.standalone) {
            if (downloadAppButtonHeader) {
                downloadAppButtonHeader.classList.remove('hidden');
            }
            if (downloadAppButtonBody) { // Show the new button in the body
                downloadAppButtonBody.classList.remove('hidden');
            }
            // If you still want the top-center banner (containing the selected button) to appear, uncomment the line below:
            // if (installBanner) { installBanner.classList.remove('hidden'); }
        }
        console.log('beforeinstallprompt event fired. PWA is installable.');
    });

    // Event listener for the "INSTALL APP" button (from the top-center banner, which was your selected code)
    if (installButton) { // Check if the element exists before adding listener
        installButton.addEventListener('click', async () => {
            if (deferredPrompt) {
                // Hide all potential install UI elements
                if (installBanner) installBanner.classList.add('hidden');
                if (downloadAppButtonHeader) downloadAppButtonHeader.classList.add('hidden');
                if (downloadAppButtonBody) downloadAppButtonBody.classList.add('hidden');

                // Show the browser's native install prompt
                deferredPrompt.prompt();
                // Wait for the user to respond to the prompt
                const { outcome } = await deferredPrompt.userChoice;
                console.log(`User response to the install prompt (from banner): ${outcome}`);
                // We've used the prompt, and can't use it again, so clear it
                deferredPrompt = null;
            }
        });
    }

    // Listen for appinstalled event to hide all install buttons/banners if already installed
    window.addEventListener('appinstalled', () => {
        if (installBanner) {
            installBanner.classList.add('hidden');
        }
        if (downloadAppButtonHeader) {
            downloadAppButtonHeader.classList.add('hidden');
        }
        if (downloadAppButtonBody) {
            downloadAppButtonBody.classList.add('hidden');
        }
        console.log('PWA was successfully installed!');
    });

    // Check if the app is already installed on page load
    // This hides the buttons/banners if the app is already in standalone mode.
    if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone) {
        if (installBanner) {
            installBanner.classList.add('hidden');
        }
        if (downloadAppButtonHeader) {
            downloadAppButtonHeader.classList.add('hidden');
        }
        if (downloadAppButtonBody) {
            downloadAppButtonBody.classList.add('hidden');
        }
        console.log('App is already running in standalone mode.');
    }

}); // End of DOMContentLoaded listener
