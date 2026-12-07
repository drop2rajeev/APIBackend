<?php

// Inbound third-party webhooks: /webhooks/* on the stateless "api" middleware group (no session, cookies or CSRF); each one verifies the sender's signature.
