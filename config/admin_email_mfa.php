<?php

return [
    // Source implementation is not production activation approval.
    'enabled' => true,
    'policy_reference' => 'OPERATOR-CHAT-APPROVAL-20261127-ADMIN9',
    // Rotate on every activation/reactivation; never reuse retired versions.
    'policy_version' => 'AUTH087-20261127-160203-9a94a526',
    // Explicit immutable user ID => reviewed mapping. No wildcard/default recipient.
    // Required keys: account_email, recipient, version, authorization_reference,
    // ownership_evidence_reference, ownership_verified_at, authorized_at, expires_at.
    // Timestamps must be ISO-8601 with an explicit timezone. No production entries
    // or ownership attestations are supplied by this source implementation.
    'accounts' => array (
  9 => 
  array (
    'account_email' => 'info@hongkongmachininggroup.com',
    'recipient' => 'lee.kien.194@gmail.com',
    'version' => 'ADMIN9-20261127-160203-b22a3ac1',
    'authorization_reference' => 'OPERATOR-CHAT-APPROVAL-20261127-ADMIN9',
    'ownership_evidence_reference' => 'OPERATOR-ATTESTED-MAILBOX-CONSENT-20261127-ADMIN9',
    'ownership_verified_at' => '2026-11-27T16:02:03+07:00',
    'authorized_at' => '2026-11-27T16:02:03+07:00',
    'expires_at' => '2027-11-27T23:59:59+07:00',
  ),
),
    // Independent, on-demand SMTP transport. Never mutate the default mailer.
    // Socket timeout only; this is NOT an aggregate delivery deadline.
    'smtp' => [
        'transport' => 'smtp',
        'scheme' => env('MAIL_SCHEME'),
        'url' => env('MAIL_URL'),
        'host' => env('MAIL_HOST', '127.0.0.1'),
        'port' => env('MAIL_PORT', 2525),
        'username' => env('MAIL_USERNAME'),
        'password' => env('MAIL_PASSWORD'),
        'timeout' => 10,
        'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
    ],
];
