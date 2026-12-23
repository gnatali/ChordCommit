<?php
// Copier en config.php (hors dépôt, jamais commité) et remplir.
// Aucun secret réel ne doit figurer dans le code source.
return [
    // Production OVH : 'mysql:host=...;dbname=...;charset=utf8mb4'
    // Tests locaux   : 'sqlite:' . __DIR__ . '/storage/test.sqlite'
    'db_dsn'      => 'sqlite:' . __DIR__ . '/storage/partitions.sqlite',
    'db_user'     => null,
    'db_password' => null,

    // Jeton secret de l'API de synchronisation Muse <-> OVH.
    // Générer une valeur longue aléatoire, la stocker dans le coffre sécurisé.
    'sync_token'  => 'CHANGER_CE_JETON',

    // URL publique du site (pour les liens dans les e-mails), sans slash final.
    'base_url'    => 'https://partitions.example.fr',

    // E-mails : adresse de l'administrateur (notifications de dépôt) et
    // expéditeur générique (pilote mail(), repli SMTP si smtp_from est vide).
    'mail_from'   => 'partitions@example.fr',
    // Nom d'expéditeur affiché dans la liste des e-mails (en-tête From,
    // encodé UTF-8). Absent : « Partitions du groupe » par défaut.
    // Chaîne vide : adresse seule, sans nom affiché.
    'mail_from_name' => 'Partitions du groupe',
    'admin_email' => 'admin@example.fr',
    // 'smtp' = relais SMTP Google Workspace du groupe (recommandé, voir README) ;
    // 'mail' = fonction mail() PHP ; 'log' = journal local (tests).
    'mail_driver' => 'log',
    // Relais SMTP Google Workspace for Nonprofits : activer le service de relais
    // dans la console d'administration (Applications > Google Workspace > Gmail >
    // Routage), expéditeurs autorisés = utilisateurs du domaine, authentification
    // SMTP requise.
    // Dissociation authentification / expédition :
    //  - smtp_user : compte Google Workspace qui s'authentifie (AUTH LOGIN),
    //    avec son mot de passe d'application ;
    //  - smtp_from : adresse d'expédition visible et d'enveloppe
    //    (MAIL FROM + en-tête From), pouvant être un alias du compte ci-dessus.
    // Laisser smtp_from vide pour réutiliser mail_from. Attention : une adresse
    // d'expédition hors du domaine Workspace peut être refusée ou réécrite par
    // le relais ; préférer une adresse ou un alias du domaine.
    'smtp_host'     => 'smtp-relay.gmail.com',
    'smtp_port'     => 587,
    'smtp_user'     => 'compte-technique@example.fr',
    'smtp_from'     => 'partitions@example.fr',
    'smtp_password' => 'MOT_DE_PASSE_APPLICATION',

    // Dossier de stockage des fichiers (PDF/DOCX), HORS dossier public.
    'storage_dir' => __DIR__ . '/storage',

    // Taille maximale d'un dépôt (octets). Spec : au moins 20 Mo côté PHP.
    'max_upload_bytes' => 20 * 1024 * 1024,

    // Cookies de session : true en production HTTPS.
    'cookie_secure' => true,
];
