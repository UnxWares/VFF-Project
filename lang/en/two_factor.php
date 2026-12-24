<?php

// Two-factor authentication (App\Services\Auth\TwoFactor, TwoFactorController, TwoFactorChallengeController,
// Pages/Auth/TwoFactor.svelte, Pages/Auth/TwoFactorChallenge.svelte, TwoFactorSecurityNotice).
return [
    'title' => 'Two-factor authentication',
    'subtitle' => 'A code from your phone on top of your password: a guessed or stolen password is no longer enough to get into your account.',
    'apps' => 'You need an authenticator app on your phone or in your password manager: Aegis, FreeOTP, 2FAS, Bitwarden, Google Authenticator, Microsoft Authenticator or another one, they all work here.',

    'status' => [
        'label' => 'Status',
        'on' => 'On',
        'off' => 'Off',
        'since' => 'On since :date',
    ],

    'required' => [
        'title' => 'Required for your role',
        'text' => 'Validators and administrators must turn on two-factor authentication to review and administer. Once it is on, reviewing opens as usual.',
        'redirected' => 'Turn on two-factor authentication to review and administer: it is required for your role.',
        'refused' => 'Two-factor authentication is required to review and administer: turn it on in your profile.',
        'optional' => 'Optional for your account, and recommended.',
    ],

    'password_label' => 'Current password',
    'password_hint' => 'To confirm it is really you.',
    'code_label' => 'App code',
    'code_hint' => '6 digits, renewed every 30 seconds.',
    'code_or_recovery_label' => 'App code or recovery code',

    'enable' => [
        'title' => 'Turn on two-factor authentication',
        'submit' => 'Start',
    ],

    'setup' => [
        'title' => 'Set-up',
        'scan' => 'Scan this QR code with your authenticator app.',
        'qr_label' => 'QR code to scan: it holds the key of the account :account for :issuer.',
        'manual' => 'No QR code reader? Add an account in the app by typing this key (“time-based” type):',
        'secret_label' => 'Key',
        'copy' => 'Copy the key',
        'copied' => 'Key copied.',
        'enter_code' => 'Then type the 6-digit code the app shows for VFF.',
        'confirm' => 'Turn on',
        'cancel' => 'Cancel set-up',
        'secret_warning' => 'Never share this key or this QR code: they make it possible to compute your codes.',
    ],

    'codes' => [
        'title' => 'Your recovery codes',
        'intro' => 'Each code lets you sign in once without your phone. Save them now somewhere safe (password manager, a sheet of paper put away): they will not be shown again.',
        'list_label' => 'Recovery codes',
        'copy' => 'Copy the codes',
        'copied' => 'Codes copied.',
        'download' => 'Download the codes',
        'file_title' => 'French Railway Lines recovery codes for :account (each works only once)',
        'continue' => 'Continue to the page you asked for',
        'remaining' => 'Recovery codes left: :count of :total',
        'low' => 'You have few recovery codes left: renew them.',
    ],

    'regenerate' => [
        'title' => 'Renew the recovery codes',
        'intro' => 'Eight new codes replace the old ones, which will stop working.',
        'submit' => 'Renew the codes',
    ],

    'devices' => [
        'title' => 'Trusted devices',
        'count' => ':count device only asks for the password (for :days days at most).|:count devices only ask for the password (for :days days at most).',
        'none' => 'No trusted device: the code is asked at every sign-in.',
        'forget' => 'Forget these devices',
    ],

    'disable' => [
        'title' => 'Turn off two-factor authentication',
        'intro' => 'Your account will only be protected by its password.',
        'intro_required' => 'Without it, you will not be able to review or administer until you turn it back on.',
        'submit' => 'Turn off',
        'confirm_title' => 'Turn off two-factor authentication?',
        'cancel' => 'Cancel',
    ],

    'invite' => [
        'title' => 'Protect your reviewer account',
        'text' => 'Your role opens reviewing and administration: with two-factor authentication, a stolen password is no longer enough to get in.',
        'dismiss' => 'Do not show this invitation again',
    ],

    'profile' => [
        'manage' => 'Manage two-factor authentication',
        'enable' => 'Turn on two-factor authentication',
    ],

    'challenge' => [
        'title' => 'Two-factor authentication',
        'subtitle' => 'Type the 6-digit code shown by your authenticator app.',
        'subtitle_recovery' => 'Type one of your recovery codes.',
        'recovery_label' => 'Recovery code',
        'recovery_hint' => 'One of the codes saved at set-up, for example k7m2p-x9qrt. Each one works only once.',
        'use_recovery' => 'Use a recovery code',
        'use_code' => 'Use the app code',
        'trust_device' => 'Do not ask for a code on this device for :days days',
        'trust_hint' => 'Only on a personal device. The password will still be asked.',
        'submit' => 'Verify',
        'cancel' => 'Back to sign-in',
        'lost' => 'Lost your phone and your recovery codes? Write to :email from your account’s address: the team will check your identity before removing two-factor authentication.',
        'expired' => 'The sign-in has expired: type your password again.',
        'recovery_used' => 'Signed in with a recovery code: you have :count left. Renew them from your profile.|Signed in with a recovery code: you have :count left. Remember to renew them from your profile.',
        'failed_title' => 'Code refused',
    ],

    'errors' => [
        'code_required' => 'Type the code.',
        'invalid_code' => 'This code is not valid: check your phone’s clock and type the code shown now (a code works only once).',
        'invalid_recovery' => 'This recovery code is not valid, or has already been used.',
        'locked' => 'Too many refused codes: typing codes is blocked for :minutes minute.|Too many refused codes: typing codes is blocked for :minutes minutes.',
        'password_required' => 'Type your current password.',
        'password_wrong' => 'Wrong password.',
        'code_format' => 'The code has 6 digits.',
    ],

    'flash' => [
        'enabled' => 'Two-factor authentication turned on.',
        'regenerated' => 'New recovery codes created: the old ones no longer work.',
        'disabled' => 'Two-factor authentication turned off.',
        'disabled_required' => 'Two-factor authentication turned off: reviewing and administering stay closed until you turn it back on.',
        'devices_forgotten' => 'Trusted devices forgotten: the code will be asked at the next sign-in.',
    ],

    'session_closed' => 'Your session was closed because your account’s two-factor authentication changed. Please sign in again.',

    'mail' => [
        'action' => 'Manage two-factor authentication',
        'not_you' => 'If this was not you, change your password right away (“Forgot password” on the sign-in page) and write to us at contact@vff-project.org.',
        'enabled' => [
            'subject' => 'Two-factor authentication turned on for your account',
            'line' => 'Two-factor authentication was turned on for your French Railway Lines account on :date at :time (Paris time).',
        ],
        'disabled' => [
            'subject' => 'Two-factor authentication turned off for your account',
            'line' => 'Two-factor authentication was turned off for your French Railway Lines account on :date at :time (Paris time): it is now protected by its password only.',
        ],
        'recovery_code_used' => [
            'subject' => 'Recovery code used on your account',
            'line' => 'A recovery code was used for your French Railway Lines account on :date at :time (Paris time). You have :remaining recovery code left.|A recovery code was used for your French Railway Lines account on :date at :time (Paris time). You have :remaining recovery codes left.',
        ],
        'recovery_codes_regenerated' => [
            'subject' => 'New recovery codes for your account',
            'line' => 'New recovery codes were created for your French Railway Lines account on :date at :time (Paris time); the old ones no longer work.',
        ],
        'locked' => [
            'subject' => 'Two-factor codes refused on your account',
            'line' => 'Several wrong two-factor codes were typed for your French Railway Lines account on :date at :time (Paris time): typing codes is blocked for :minutes minute. Getting that far requires knowing your password.|Several wrong two-factor codes were typed for your French Railway Lines account on :date at :time (Paris time): typing codes is blocked for :minutes minutes. Getting that far requires knowing your password.',
        ],
        'reset_by_team' => [
            'subject' => 'Two-factor authentication removed from your account',
            'line' => 'At your request, the French Railway Lines team removed two-factor authentication from your account on :date at :time (Paris time). Turn it back on from your profile with your new device.',
        ],
    ],
];
