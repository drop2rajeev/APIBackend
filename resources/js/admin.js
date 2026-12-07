// Super admin panel scripts: only the Bootstrap dropdown (lightweight), plus a show / hide eye on every password field.
import 'bootstrap/js/dist/dropdown';

// Light / dark switch; the choice is remembered per browser (the head script applies it before paint).
document.querySelectorAll('[data-theme-toggle]').forEach((button) => button.addEventListener('click', () => {
    const next = document.documentElement.dataset.bsTheme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.bsTheme = next;
    try { localStorage.setItem('sa-theme', next); } catch (e) { /* private mode: theme still switches for this page */ }
}));

const eye = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5c-5 0-9.3 3.1-11 7 1.7 3.9 6 7 11 7s9.3-3.1 11-7c-1.7-3.9-6-7-11-7zm0 11.5A4.5 4.5 0 1 1 16.5 12 4.5 4.5 0 0 1 12 16.5zm0-7A2.5 2.5 0 1 0 14.5 12 2.5 2.5 0 0 0 12 9.5z"/></svg>';
const eyeOff = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.1 3.5 3.5 2.1l18.4 18.4-1.4 1.4-3.3-3.3A11.8 11.8 0 0 1 12 19c-5 0-9.3-3.1-11-7a12.5 12.5 0 0 1 3.9-4.9zM12 5c5 0 9.3 3.1 11 7a12.4 12.4 0 0 1-2.8 4l-3.6-3.6A4.5 4.5 0 0 0 11.6 7.4L9.1 5.4A11.9 11.9 0 0 1 12 5zm-4.4 5.1a4.5 4.5 0 0 0 6.3 6.3l-1.5-1.5a2.5 2.5 0 0 1-3.3-3.3z"/></svg>';

document.querySelectorAll('input[type="password"]').forEach((input) => {
    const wrapper = document.createElement('div');
    wrapper.className = 'sa-password';
    input.parentNode.insertBefore(wrapper, input);
    wrapper.appendChild(input);

    // Bootstrap shows .invalid-feedback only as a sibling of the input; after wrapping it must be shown explicitly.
    const feedback = wrapper.nextElementSibling;
    if (input.classList.contains('is-invalid') && feedback?.classList.contains('invalid-feedback')) {
        feedback.classList.add('d-block');
    }

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'sa-password-toggle';
    toggle.setAttribute('aria-label', 'Show password');
    toggle.setAttribute('aria-pressed', 'false');
    toggle.innerHTML = eye;
    toggle.addEventListener('click', () => {
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        toggle.innerHTML = show ? eyeOff : eye;
        toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        toggle.setAttribute('aria-pressed', String(show));
        input.focus();
    });
    wrapper.appendChild(toggle);
});

// Push: only when the server printed the FCM config. The Firebase SDK is downloaded on demand, so pages stay light for everyone else.
const fcmMeta = document.querySelector('meta[name="fcm-config"]');
const enableBox = document.querySelector('[data-push-enable]');

async function registerPush() {
    const config = JSON.parse(fcmMeta.content);
    const [{ initializeApp }, { getMessaging, getToken }] = await Promise.all([import('@firebase/app'), import('@firebase/messaging')]);
    const worker = await navigator.serviceWorker.register(`/firebase-messaging-sw.js?config=${encodeURIComponent(JSON.stringify(config))}`);
    const token = await getToken(getMessaging(initializeApp(config)), { vapidKey: config.vapidKey, serviceWorkerRegistration: worker });

    await fetch(fcmMeta.dataset.registerUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        body: JSON.stringify({ device_token: token, device_name: navigator.userAgentData?.platform ? `${navigator.userAgentData.brands?.[0]?.brand ?? 'Browser'} on ${navigator.userAgentData.platform}` : 'Web browser' }),
    });
}

if (fcmMeta && 'serviceWorker' in navigator && 'Notification' in window) {
    if (Notification.permission === 'granted') {
        registerPush().catch(() => {});
    } else if (Notification.permission === 'default' && enableBox) {
        enableBox.classList.remove('d-none');
        enableBox.querySelector('button').addEventListener('click', async () => {
            if (await Notification.requestPermission() === 'granted') {
                await registerPush();
                enableBox.classList.add('d-none');
            }
        });
    }
}

// Forms with a frequency select show only the fields of the chosen frequency (data-frequency-field="weekly monthly").
document.querySelectorAll('[data-frequency]').forEach((select) => {
    const sync = () => select.form.querySelectorAll('[data-frequency-field]').forEach((field) => {
        field.hidden = ! field.dataset.frequencyField.split(' ').includes(select.value);
    });
    select.addEventListener('change', sync);
    sync();
});

// [data-reveal="#id"] buttons show / hide a panel (e.g. the New config form) and focus its first field.
document.querySelectorAll('[data-reveal]').forEach((button) => button.addEventListener('click', () => {
    const panel = document.querySelector(button.dataset.reveal);
    panel.hidden = ! panel.hidden;
    document.querySelectorAll(`[data-reveal="${button.dataset.reveal}"][aria-expanded]`).forEach((b) => b.setAttribute('aria-expanded', String(! panel.hidden)));
    if (! panel.hidden) { panel.querySelector('input, textarea')?.focus(); }
}));

// [data-countdown="seconds"] buttons stay disabled until the wait is over (e.g. "Send a new code" after 30 s); the server enforces it too.
document.querySelectorAll('[data-countdown]').forEach((button) => {
    let left = Number(button.dataset.countdown) || 0;
    const label = button.dataset.countdownLabel || button.textContent;
    const tick = () => {
        button.disabled = left > 0;
        button.textContent = left > 0 ? `${label} in ${left}s` : label;
        if (left-- > 0) { setTimeout(tick, 1000); }
    };
    tick();
});
