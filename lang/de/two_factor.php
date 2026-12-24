<?php

// Zwei-Faktor-Authentifizierung (App\Services\Auth\TwoFactor, TwoFactorController, TwoFactorChallengeController,
// Pages/Auth/TwoFactor.svelte, Pages/Auth/TwoFactorChallenge.svelte, TwoFactorSecurityNotice).
return [
    'title' => 'Zwei-Faktor-Authentifizierung',
    'subtitle' => 'Ein Code von Ihrem Telefon zusätzlich zum Passwort: Ein erratenes oder gestohlenes Passwort reicht nicht mehr, um in Ihr Konto zu gelangen.',
    'apps' => 'Sie brauchen eine Authenticator-App auf Ihrem Telefon oder in Ihrem Passwortmanager: Aegis, FreeOTP, 2FAS, Bitwarden, Google Authenticator, Microsoft Authenticator oder eine andere, hier funktionieren alle.',

    'status' => [
        'label' => 'Status',
        'on' => 'Aktiv',
        'off' => 'Inaktiv',
        'since' => 'Aktiv seit :date',
    ],

    'required' => [
        'title' => 'Für Ihre Rolle Pflicht',
        'text' => 'Prüfer und Administratoren müssen die Zwei-Faktor-Authentifizierung aktivieren, um zu sichten und zu verwalten. Sobald sie aktiv ist, öffnet sich die Sichtung wie gewohnt.',
        'redirected' => 'Aktivieren Sie die Zwei-Faktor-Authentifizierung, um zu sichten und zu verwalten: Für Ihre Rolle ist sie Pflicht.',
        'refused' => 'Zum Sichten und Verwalten ist die Zwei-Faktor-Authentifizierung Pflicht: Aktivieren Sie sie in Ihrem Profil.',
        'optional' => 'Für Ihr Konto freiwillig und empfohlen.',
    ],

    'password_label' => 'Aktuelles Passwort',
    'password_hint' => 'Zur Bestätigung, dass Sie es sind.',
    'code_label' => 'Code der App',
    'code_hint' => '6 Ziffern, alle 30 Sekunden neu.',
    'code_or_recovery_label' => 'Code der App oder Wiederherstellungscode',

    'enable' => [
        'title' => 'Zwei-Faktor-Authentifizierung aktivieren',
        'submit' => 'Aktivierung beginnen',
    ],

    'setup' => [
        'title' => 'Aktivierung',
        'scan' => 'Scannen Sie diesen QR-Code mit Ihrer Authenticator-App.',
        'qr_label' => 'Zu scannender QR-Code: Er enthält den Schlüssel des Kontos :account für :issuer.',
        'manual' => 'Kein QR-Code-Leser? Legen Sie in der App ein Konto an und geben Sie diesen Schlüssel ein (Typ „zeitbasiert“):',
        'secret_label' => 'Schlüssel',
        'copy' => 'Schlüssel kopieren',
        'copied' => 'Schlüssel kopiert.',
        'enter_code' => 'Geben Sie dann den 6-stelligen Code ein, den die App für VFF anzeigt.',
        'confirm' => 'Aktivieren',
        'cancel' => 'Aktivierung abbrechen',
        'secret_warning' => 'Geben Sie diesen Schlüssel und diesen QR-Code niemals weiter: Mit ihnen lassen sich Ihre Codes berechnen.',
    ],

    'codes' => [
        'title' => 'Ihre Wiederherstellungscodes',
        'intro' => 'Jeder Code erlaubt eine einzige Anmeldung ohne Ihr Telefon. Speichern Sie sie jetzt an einem sicheren Ort (Passwortmanager, ein gut verwahrtes Blatt Papier): Sie werden nicht noch einmal angezeigt.',
        'list_label' => 'Wiederherstellungscodes',
        'copy' => 'Codes kopieren',
        'copied' => 'Codes kopiert.',
        'download' => 'Codes herunterladen',
        'file_title' => 'Wiederherstellungscodes von Französische Bahnstrecken für :account (jeder gilt nur einmal)',
        'continue' => 'Weiter zur gewünschten Seite',
        'remaining' => 'Verbleibende Wiederherstellungscodes: :count von :total',
        'low' => 'Sie haben nur noch wenige Wiederherstellungscodes: Erneuern Sie sie.',
    ],

    'regenerate' => [
        'title' => 'Wiederherstellungscodes erneuern',
        'intro' => 'Acht neue Codes ersetzen die alten, die dann nicht mehr gelten.',
        'submit' => 'Codes erneuern',
    ],

    'devices' => [
        'title' => 'Vertrauenswürdige Geräte',
        'count' => ':count Gerät fragt nur nach dem Passwort (höchstens :days Tage lang).|:count Geräte fragen nur nach dem Passwort (höchstens :days Tage lang).',
        'none' => 'Kein vertrauenswürdiges Gerät: Der Code wird bei jeder Anmeldung abgefragt.',
        'forget' => 'Diese Geräte vergessen',
    ],

    'disable' => [
        'title' => 'Zwei-Faktor-Authentifizierung deaktivieren',
        'intro' => 'Ihr Konto ist dann nur noch durch sein Passwort geschützt.',
        'intro_required' => 'Ohne sie können Sie bis zur erneuten Aktivierung weder sichten noch verwalten.',
        'submit' => 'Deaktivieren',
        'confirm_title' => 'Zwei-Faktor-Authentifizierung deaktivieren?',
        'cancel' => 'Abbrechen',
    ],

    'invite' => [
        'title' => 'Schützen Sie Ihr Prüferkonto',
        'text' => 'Ihre Rolle öffnet die Sichtung und die Verwaltung: Mit der Zwei-Faktor-Authentifizierung reicht ein gestohlenes Passwort nicht mehr aus, um hineinzukommen.',
        'dismiss' => 'Diese Einladung nicht mehr anzeigen',
    ],

    'profile' => [
        'manage' => 'Zwei-Faktor-Authentifizierung verwalten',
        'enable' => 'Zwei-Faktor-Authentifizierung aktivieren',
    ],

    'challenge' => [
        'title' => 'Zwei-Faktor-Authentifizierung',
        'subtitle' => 'Geben Sie den 6-stelligen Code ein, den Ihre Authenticator-App anzeigt.',
        'subtitle_recovery' => 'Geben Sie einen Ihrer Wiederherstellungscodes ein.',
        'recovery_label' => 'Wiederherstellungscode',
        'recovery_hint' => 'Einer der bei der Aktivierung gespeicherten Codes, zum Beispiel k7m2p-x9qrt. Jeder gilt nur einmal.',
        'use_recovery' => 'Wiederherstellungscode verwenden',
        'use_code' => 'Code der App verwenden',
        'trust_device' => 'Auf diesem Gerät :days Tage lang keinen Code mehr abfragen',
        'trust_hint' => 'Nur auf einem persönlichen Gerät. Das Passwort wird weiterhin abgefragt.',
        'submit' => 'Prüfen',
        'cancel' => 'Zurück zur Anmeldung',
        'lost' => 'Telefon und Wiederherstellungscodes verloren? Schreiben Sie von der Adresse Ihres Kontos an :email: Das Team prüft Ihre Identität, bevor es die Zwei-Faktor-Authentifizierung entfernt.',
        'expired' => 'Die Anmeldung ist abgelaufen: Geben Sie Ihr Passwort erneut ein.',
        'recovery_used' => 'Anmeldung mit einem Wiederherstellungscode: Sie haben noch :count. Erneuern Sie die Codes in Ihrem Profil.|Anmeldung mit einem Wiederherstellungscode: Sie haben noch :count. Denken Sie daran, die Codes in Ihrem Profil zu erneuern.',
        'failed_title' => 'Code abgelehnt',
    ],

    'errors' => [
        'code_required' => 'Geben Sie den Code ein.',
        'invalid_code' => 'Dieser Code ist ungültig: Prüfen Sie die Uhrzeit Ihres Telefons und geben Sie den jetzt angezeigten Code ein (ein Code gilt nur einmal).',
        'invalid_recovery' => 'Dieser Wiederherstellungscode ist ungültig oder wurde schon verwendet.',
        'locked' => 'Zu viele abgelehnte Codes: Die Eingabe ist :minutes Minute lang gesperrt.|Zu viele abgelehnte Codes: Die Eingabe ist :minutes Minuten lang gesperrt.',
        'password_required' => 'Geben Sie Ihr aktuelles Passwort ein.',
        'password_wrong' => 'Falsches Passwort.',
        'code_format' => 'Der Code hat 6 Ziffern.',
    ],

    'flash' => [
        'enabled' => 'Zwei-Faktor-Authentifizierung aktiviert.',
        'regenerated' => 'Neue Wiederherstellungscodes erstellt: Die alten gelten nicht mehr.',
        'disabled' => 'Zwei-Faktor-Authentifizierung deaktiviert.',
        'disabled_required' => 'Zwei-Faktor-Authentifizierung deaktiviert: Sichtung und Verwaltung bleiben bis zur erneuten Aktivierung geschlossen.',
        'devices_forgotten' => 'Vertrauenswürdige Geräte vergessen: Der Code wird bei der nächsten Anmeldung abgefragt.',
    ],

    'session_closed' => 'Ihre Sitzung wurde beendet, weil sich die Zwei-Faktor-Authentifizierung Ihres Kontos geändert hat. Melden Sie sich erneut an.',

    'mail' => [
        'action' => 'Zwei-Faktor-Authentifizierung verwalten',
        'not_you' => 'Falls Sie das nicht waren, ändern Sie sofort Ihr Passwort („Passwort vergessen“ auf der Anmeldeseite) und schreiben Sie uns an contact@vff-project.org.',
        'enabled' => [
            'subject' => 'Zwei-Faktor-Authentifizierung für Ihr Konto aktiviert',
            'line' => 'Die Zwei-Faktor-Authentifizierung wurde für Ihr Konto bei Französische Bahnstrecken am :date um :time Uhr (Pariser Zeit) aktiviert.',
        ],
        'disabled' => [
            'subject' => 'Zwei-Faktor-Authentifizierung für Ihr Konto deaktiviert',
            'line' => 'Die Zwei-Faktor-Authentifizierung wurde für Ihr Konto bei Französische Bahnstrecken am :date um :time Uhr (Pariser Zeit) deaktiviert: Es ist nur noch durch sein Passwort geschützt.',
        ],
        'recovery_code_used' => [
            'subject' => 'Wiederherstellungscode für Ihr Konto verwendet',
            'line' => 'Für Ihr Konto bei Französische Bahnstrecken wurde am :date um :time Uhr (Pariser Zeit) ein Wiederherstellungscode verwendet. Sie haben noch :remaining Wiederherstellungscode.|Für Ihr Konto bei Französische Bahnstrecken wurde am :date um :time Uhr (Pariser Zeit) ein Wiederherstellungscode verwendet. Sie haben noch :remaining Wiederherstellungscodes.',
        ],
        'recovery_codes_regenerated' => [
            'subject' => 'Neue Wiederherstellungscodes für Ihr Konto',
            'line' => 'Für Ihr Konto bei Französische Bahnstrecken wurden am :date um :time Uhr (Pariser Zeit) neue Wiederherstellungscodes erstellt; die alten gelten nicht mehr.',
        ],
        'locked' => [
            'subject' => 'Abgelehnte Codes der Zwei-Faktor-Authentifizierung für Ihr Konto',
            'line' => 'Für Ihr Konto bei Französische Bahnstrecken wurden am :date um :time Uhr (Pariser Zeit) mehrere falsche Codes eingegeben: Die Eingabe von Codes ist :minutes Minute lang gesperrt. So weit kommt nur, wer Ihr Passwort kennt.|Für Ihr Konto bei Französische Bahnstrecken wurden am :date um :time Uhr (Pariser Zeit) mehrere falsche Codes eingegeben: Die Eingabe von Codes ist :minutes Minuten lang gesperrt. So weit kommt nur, wer Ihr Passwort kennt.',
        ],
        'reset_by_team' => [
            'subject' => 'Zwei-Faktor-Authentifizierung von Ihrem Konto entfernt',
            'line' => 'Auf Ihre Bitte hat das Team von Französische Bahnstrecken die Zwei-Faktor-Authentifizierung Ihres Kontos am :date um :time Uhr (Pariser Zeit) entfernt. Aktivieren Sie sie in Ihrem Profil mit Ihrem neuen Gerät wieder.',
        ],
    ],
];
