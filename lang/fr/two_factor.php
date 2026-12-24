<?php

// Double authentification (App\Services\Auth\TwoFactor, TwoFactorController, TwoFactorChallengeController,
// Pages/Auth/TwoFactor.svelte, Pages/Auth/TwoFactorChallenge.svelte, TwoFactorSecurityNotice).
return [
    'title' => 'Double authentification',
    'subtitle' => 'Un code de votre téléphone en plus du mot de passe : un mot de passe deviné ou volé ne suffit plus pour entrer dans votre compte.',
    'apps' => 'Il vous faut une application d’authentification sur votre téléphone ou dans votre gestionnaire de mots de passe : Aegis, FreeOTP, 2FAS, Bitwarden, Google Authenticator, Microsoft Authenticator ou une autre, elles se valent toutes ici.',

    'status' => [
        'label' => 'État',
        'on' => 'Active',
        'off' => 'Inactive',
        'since' => 'Active depuis le :date',
    ],

    'required' => [
        'title' => 'Obligatoire pour votre rôle',
        'text' => 'Les validateurs et les administrateurs doivent activer la double authentification pour relire et administrer. Une fois active, la relecture s’ouvre normalement.',
        'redirected' => 'Activez la double authentification pour relire et administrer : elle est obligatoire pour votre rôle.',
        'refused' => 'Double authentification obligatoire pour relire et administrer : activez-la dans votre profil.',
        'optional' => 'Facultative pour votre compte, et recommandée.',
    ],

    'password_label' => 'Mot de passe actuel',
    'password_hint' => 'Pour confirmer que c’est bien vous.',
    'code_label' => 'Code de l’application',
    'code_hint' => '6 chiffres, renouvelés toutes les 30 secondes.',
    'code_or_recovery_label' => 'Code de l’application ou code de secours',

    'enable' => [
        'title' => 'Activer la double authentification',
        'submit' => 'Commencer l’activation',
    ],

    'setup' => [
        'title' => 'Activation',
        'scan' => 'Scannez ce QR code avec votre application d’authentification.',
        'qr_label' => 'QR code à scanner : il contient la clé du compte :account pour :issuer.',
        'manual' => 'Pas de lecteur de QR code ? Ajoutez un compte dans l’application en saisissant cette clé (type « basé sur le temps ») :',
        'secret_label' => 'Clé',
        'copy' => 'Copier la clé',
        'copied' => 'Clé copiée.',
        'enter_code' => 'Saisissez ensuite le code à 6 chiffres que l’application affiche pour VFF.',
        'confirm' => 'Activer',
        'cancel' => 'Annuler l’activation',
        'secret_warning' => 'Ne communiquez jamais cette clé ni ce QR code : ils permettent de calculer vos codes.',
    ],

    'codes' => [
        'title' => 'Vos codes de secours',
        'intro' => 'Chaque code permet une seule connexion sans votre téléphone. Enregistrez-les maintenant dans un endroit sûr (gestionnaire de mots de passe, feuille rangée) : ils ne seront plus affichés.',
        'list_label' => 'Codes de secours',
        'copy' => 'Copier les codes',
        'copied' => 'Codes copiés.',
        'download' => 'Télécharger les codes',
        'file_title' => 'Codes de secours de Voies Ferrées de France pour :account (chacun ne sert qu’une fois)',
        'continue' => 'Continuer vers la page demandée',
        'remaining' => 'Codes de secours restants : :count sur :total',
        'low' => 'Il vous reste peu de codes de secours : renouvelez-les.',
    ],

    'regenerate' => [
        'title' => 'Renouveler les codes de secours',
        'intro' => 'Huit nouveaux codes remplacent les anciens, qui ne vaudront plus.',
        'submit' => 'Renouveler les codes',
    ],

    'devices' => [
        'title' => 'Appareils de confiance',
        'count' => ':count appareil ne demande que le mot de passe (pendant :days jours au plus).|:count appareils ne demandent que le mot de passe (pendant :days jours au plus).',
        'none' => 'Aucun appareil de confiance : le code est demandé à chaque connexion.',
        'forget' => 'Oublier ces appareils',
    ],

    'disable' => [
        'title' => 'Désactiver la double authentification',
        'intro' => 'Votre compte ne sera plus protégé que par son mot de passe.',
        'intro_required' => 'Sans elle, vous ne pourrez plus relire ni administrer jusqu’à sa réactivation.',
        'submit' => 'Désactiver',
        'confirm_title' => 'Désactiver la double authentification ?',
        'cancel' => 'Annuler',
    ],

    'invite' => [
        'title' => 'Protégez votre compte de relecture',
        'text' => 'Votre rôle ouvre la relecture et l’administration : avec la double authentification, un mot de passe volé ne suffit plus pour y entrer.',
        'dismiss' => 'Ne plus afficher cette invitation',
    ],

    'profile' => [
        'manage' => 'Gérer la double authentification',
        'enable' => 'Activer la double authentification',
    ],

    'challenge' => [
        'title' => 'Double authentification',
        'subtitle' => 'Saisissez le code à 6 chiffres affiché par votre application d’authentification.',
        'subtitle_recovery' => 'Saisissez un de vos codes de secours.',
        'recovery_label' => 'Code de secours',
        'recovery_hint' => 'Un des codes notés à l’activation, par exemple k7m2p-x9qrt. Chacun ne sert qu’une fois.',
        'use_recovery' => 'Utiliser un code de secours',
        'use_code' => 'Utiliser le code de l’application',
        'trust_device' => 'Ne plus demander de code sur cet appareil pendant :days jours',
        'trust_hint' => 'Seulement sur un appareil personnel. Le mot de passe restera demandé.',
        'submit' => 'Vérifier',
        'cancel' => 'Revenir à la connexion',
        'lost' => 'Téléphone et codes de secours perdus ? Écrivez à :email depuis l’adresse de votre compte : l’équipe vérifiera votre identité avant de retirer la double authentification.',
        'expired' => 'La connexion a expiré : saisissez de nouveau votre mot de passe.',
        'recovery_used' => 'Connexion avec un code de secours : il vous en reste :count. Renouvelez-les depuis votre profil.|Connexion avec un code de secours : il vous en reste :count. Pensez à les renouveler depuis votre profil.',
        'failed_title' => 'Code refusé',
    ],

    'errors' => [
        'code_required' => 'Saisissez le code.',
        'invalid_code' => 'Ce code n’est pas valable : vérifiez l’heure de votre téléphone et saisissez le code affiché maintenant (un code ne sert qu’une fois).',
        'invalid_recovery' => 'Ce code de secours n’est pas valable, ou a déjà servi.',
        'locked' => 'Trop de codes refusés : la saisie est bloquée pendant :minutes minute.|Trop de codes refusés : la saisie est bloquée pendant :minutes minutes.',
        'password_required' => 'Saisissez votre mot de passe actuel.',
        'password_wrong' => 'Mot de passe incorrect.',
        'code_format' => 'Le code compte 6 chiffres.',
    ],

    'flash' => [
        'enabled' => 'Double authentification activée.',
        'regenerated' => 'Nouveaux codes de secours créés : les anciens ne valent plus.',
        'disabled' => 'Double authentification désactivée.',
        'disabled_required' => 'Double authentification désactivée : la relecture et l’administration restent fermées jusqu’à sa réactivation.',
        'devices_forgotten' => 'Appareils de confiance oubliés : le code sera demandé à la prochaine connexion.',
    ],

    'session_closed' => 'Votre session a été fermée, car la double authentification de votre compte a changé. Connectez-vous de nouveau.',

    'mail' => [
        'action' => 'Gérer la double authentification',
        'not_you' => 'Si ce n’est pas vous, changez tout de suite votre mot de passe (« Mot de passe oublié » sur la page de connexion) et écrivez-nous à contact@vff-project.org.',
        'enabled' => [
            'subject' => 'Double authentification activée sur votre compte',
            'line' => 'La double authentification a été activée sur votre compte Voies Ferrées de France le :date à :time (heure de Paris).',
        ],
        'disabled' => [
            'subject' => 'Double authentification désactivée sur votre compte',
            'line' => 'La double authentification a été désactivée sur votre compte Voies Ferrées de France le :date à :time (heure de Paris) : il n’est plus protégé que par son mot de passe.',
        ],
        'recovery_code_used' => [
            'subject' => 'Code de secours utilisé sur votre compte',
            'line' => 'Un code de secours a servi pour votre compte Voies Ferrées de France le :date à :time (heure de Paris). Il vous reste :remaining code de secours.|Un code de secours a servi pour votre compte Voies Ferrées de France le :date à :time (heure de Paris). Il vous reste :remaining codes de secours.',
        ],
        'recovery_codes_regenerated' => [
            'subject' => 'Nouveaux codes de secours pour votre compte',
            'line' => 'De nouveaux codes de secours ont été créés pour votre compte Voies Ferrées de France le :date à :time (heure de Paris) ; les anciens ne valent plus.',
        ],
        'locked' => [
            'subject' => 'Codes de double authentification refusés sur votre compte',
            'line' => 'Plusieurs codes de double authentification faux ont été saisis pour votre compte Voies Ferrées de France, le :date à :time (heure de Paris) : la saisie de codes est bloquée pendant :minutes minute. Pour en arriver là, il faut connaître votre mot de passe.|Plusieurs codes de double authentification faux ont été saisis pour votre compte Voies Ferrées de France, le :date à :time (heure de Paris) : la saisie de codes est bloquée pendant :minutes minutes. Pour en arriver là, il faut connaître votre mot de passe.',
        ],
        'reset_by_team' => [
            'subject' => 'Double authentification retirée de votre compte',
            'line' => 'À votre demande, l’équipe de Voies Ferrées de France a retiré la double authentification de votre compte le :date à :time (heure de Paris). Réactivez-la depuis votre profil avec votre nouvel appareil.',
        ],
    ],
];
