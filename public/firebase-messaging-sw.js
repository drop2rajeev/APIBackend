// Shows admin push notifications while the panel tab is closed; the Firebase web config arrives in the ?config= query string.
importScripts('https://www.gstatic.com/firebasejs/13.4.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/13.4.0/firebase-messaging-compat.js');

firebase.initializeApp(JSON.parse(new URL(self.location).searchParams.get('config')));
firebase.messaging();
