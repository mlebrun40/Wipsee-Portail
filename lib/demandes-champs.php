<?php
// ============================================================
//  Demandes — définition des formulaires publics (v2.9.0)
//
//  Une seule table de définition sert à : afficher le formulaire public, valider la saisie,
//  afficher la fiche côté équipe et produire l'export CSV.
//  Champ : cle, label, type (text|email|tel|date|nombre|textarea|select|radio|case|cases|fichier|lieu),
//          requis (true|false|'mineur'|['cle'=>…, 'val'=>…]), options, aide, sensible, si (condition d'affichage),
//          colonne (true = stocké dans une colonne de la table demandes et non dans « donnees »).
//  Repris de wipseeconnect.eu (?page=rdv_demande_info et ?page=formulaires), décembre 2026.
// ============================================================

const DEMANDES_OUI_NON = ['oui' => 'Oui', 'non' => 'Non'];

/** Types de demande : rdv + les 4 candidatures. */
function demandes_types(): array
{
    return [
        'rdv'             => ['titre' => 'Demande de rendez-vous', 'court' => 'RDV / information', 'icone' => '📅', 'description' => 'Une question, un projet ? Un conseiller Wipsee vous rappelle ou vous reçoit.'],
        'mobilite'        => ['titre' => 'Candidature mobilité', 'court' => 'Mobilité', 'icone' => '✈️', 'description' => 'Partir en Europe avec un de nos projets de mobilité (Erasmus+, Discover EU…).'],
        'stage'           => ['titre' => 'Candidature stage', 'court' => 'Stage', 'icone' => '📚', 'description' => 'Effectuer votre stage à la Maison de l’Europe des Landes Wipsee.'],
        'service_civique' => ['titre' => 'Candidature service civique', 'court' => 'Service civique', 'icone' => '🤝', 'description' => 'Vous engager en service civique à nos côtés.'],
        'benevolat'       => ['titre' => 'Candidature bénévolat', 'court' => 'Bénévolat', 'icone' => '❤️', 'description' => 'Donner de votre temps et participer à la vie de l’association.'],
    ];
}

function demandes_est_candidature(string $type): bool
{
    return $type !== 'rdv' && isset(demandes_types()[$type]);
}

/** Statuts de suivi d'une demande de RDV (repris de wipseeconnect). */
function demandes_statuts_rdv(): array
{
    return [
        'depot_demande'       => 'Demande déposée',
        'reponse_faite'       => 'Réponse faite',
        'message_mail_envoye' => 'Message / mail envoyé',
        'rdv_fixe'            => 'RDV fixé',
        'rdv_realise'         => 'RDV réalisé',
        'parcours_enclenche'  => 'Parcours enclenché',
        'pas_suite'           => 'Pas de suite donnée',
        'clos_accompagnement' => 'Accompagnement clos',
    ];
}

/** Statuts d'une candidature (parcours en étapes). */
function demandes_statuts_candidature(): array
{
    return [
        'recue'           => 'Reçue — à vérifier',
        'documents'       => 'Validée — documents attendus',
        'documents_recus' => 'Documents déposés — à vérifier',
        'acceptee'        => 'Acceptée',
        'refusee'         => 'Refusée',
    ];
}

function demandes_statut_libelle(array $d): string
{
    $l = $d['type'] === 'rdv' ? demandes_statuts_rdv() : demandes_statuts_candidature();
    return $l[$d['statut']] ?? $d['statut'];
}

/** Couleur de badge (wip-badge--…) d'un statut. */
function demandes_statut_couleur(array $d): string
{
    return match ($d['statut']) {
        'depot_demande', 'recue', 'documents_recus' => 'avertissement',
        'documents', 'rdv_fixe', 'reponse_faite', 'message_mail_envoye' => 'info',
        'acceptee', 'rdv_realise', 'parcours_enclenche' => 'succes',
        'refusee', 'pas_suite' => 'danger',
        default => 'neutre',
    };
}

/** Pièces justificatives possibles (étape 2 des candidatures). */
function demandes_documents_catalogue(): array
{
    return [
        'cv'                      => 'CV',
        'carte_id'                => 'Pièce d’identité recto-verso (carte d’identité ou passeport)',
        'carte_vitale'            => 'Carte Vitale (ou CEAM pour un séjour hors de France)',
        'rib'                     => 'RIB',
        'attestation_assurance'   => 'Attestation de responsabilité civile en cours de validité',
        'autorisation_territoire' => 'Autorisation de sortie du territoire (doit mentionner la pièce d’identité du parent ou tuteur)',
        'id_parent'               => 'Pièce d’identité du parent ou tuteur',
        'lettre_motivation'       => 'Lettre de motivation',
    ];
}

// ── Champs communs ───────────────────────────────────────────

function demandes_champs_identite(bool $naissance): array
{
    $c = [
        ['cle' => 'prenom', 'label' => 'Prénom', 'type' => 'text', 'requis' => true, 'colonne' => true, 'auto' => 'given-name'],
        ['cle' => 'nom', 'label' => 'Nom', 'type' => 'text', 'requis' => true, 'colonne' => true, 'auto' => 'family-name'],
    ];
    if ($naissance) {
        $c[] = ['cle' => 'date_naissance', 'label' => 'Date de naissance', 'type' => 'date', 'requis' => true, 'colonne' => true, 'auto' => 'bday'];
        $c[] = ['cle' => 'genre', 'label' => 'Genre', 'type' => 'radio', 'requis' => true, 'options' => ['homme' => 'Homme', 'femme' => 'Femme', 'autre' => 'Autre', 'nsp' => 'Je ne souhaite pas répondre']];
    }
    $c[] = ['cle' => 'email', 'label' => 'E-mail', 'type' => 'email', 'requis' => true, 'colonne' => true, 'auto' => 'email'];
    $c[] = ['cle' => 'telephone', 'label' => 'Téléphone', 'type' => 'tel', 'requis' => true, 'colonne' => true, 'auto' => 'tel'];
    return $c;
}

/** Question commune aux candidatures : fait-elle suite à une offre publiée ? */
function demandes_champs_offre(): array
{
    return [
        ['cle' => 'offre_publiee', 'label' => 'Votre candidature fait-elle suite à une offre publiée ?', 'type' => 'radio', 'requis' => true, 'options' => DEMANDES_OUI_NON],
        ['cle' => 'offre_reference', 'label' => 'Lien ou intitulé de l’offre', 'type' => 'text', 'requis' => false, 'aide' => 'Facultatif : l’adresse de l’annonce ou son titre, et où vous l’avez vue.', 'si' => ['cle' => 'offre_publiee', 'val' => 'oui']],
    ];
}

function demandes_section_rgpd(): array
{
    return [
        'titre' => 'Protection de vos données',
        'intro' => 'Vos informations servent uniquement à traiter votre demande par l’équipe de la Maison de l’Europe des Landes Wipsee. Elles ne sont jamais transmises à des tiers sans votre accord. Vous pouvez demander à tout moment leur consultation, leur correction ou leur suppression en écrivant à ' . DEMANDES_CONTACT . '.',
        'champs' => [
            ['cle' => 'consentement_rgpd', 'label' => 'J’accepte que mes données personnelles soient traitées pour cette demande', 'type' => 'case', 'requis' => true],
        ],
    ];
}

/** Sections du formulaire d'un type. $ctx : ['lieux' => [id => lieu]] pour la mobilité. */
function demandes_sections(string $type, array $ctx = []): array
{
    switch ($type) {
        case 'rdv':
            return [
                ['titre' => 'Vos coordonnées', 'champs' => array_merge(demandes_champs_identite(false), [
                    ['cle' => 'ville', 'label' => 'Ville', 'type' => 'text', 'requis' => true, 'auto' => 'address-level2'],
                    ['cle' => 'code_postal', 'label' => 'Code postal', 'type' => 'text', 'requis' => true, 'auto' => 'postal-code', 'motif' => '[0-9A-Za-z \-]{3,10}'],
                    ['cle' => 'statut', 'label' => 'Votre situation', 'type' => 'select', 'requis' => true, 'options' => [
                        'jeune_moins_18' => 'Jeune de moins de 18 ans', 'etudiant' => 'Étudiant·e', 'demandeur_emploi' => 'Demandeur·se d’emploi',
                        'salarie' => 'Salarié·e', 'cesure' => 'Année de césure', 'retraite' => 'À la retraite', 'parent' => 'Parent',
                        'demandeur_asile' => 'Demandeur·se d’asile', 'entreprise' => 'Entreprise', 'prof_education' => 'Professionnel·le de l’éducation',
                        'autres' => 'Autre situation', 'autre' => 'Je ne souhaite pas répondre',
                    ]],
                ])],
                ['titre' => 'Votre demande', 'champs' => [
                    ['cle' => 'raison', 'label' => 'Raison de votre demande', 'type' => 'textarea', 'requis' => true, 'aide' => 'Expliquez en quelques lignes votre projet ou votre question.'],
                    ['cle' => 'mode_rdv', 'label' => 'Comment souhaitez-vous échanger ?', 'type' => 'radio', 'requis' => true, 'options' => [
                        'visio' => 'Rendez-vous en visio', 'presentiel' => 'Rendez-vous en présentiel (Pontonx-sur-l’Adour)', 'telephone' => 'Seulement un appel téléphonique',
                    ]],
                    ['cle' => 'attentes', 'label' => 'Vos attentes (au moins une)', 'type' => 'cases', 'requis' => true, 'options' => [
                        'etudier_etranger' => 'Étudier à l’étranger', 'mobilites_erasmus' => 'Participer à nos mobilités Erasmus+',
                        'stage_etranger' => 'Effectuer un stage à l’étranger', 'volontariat_ces' => 'Faire un volontariat (Corps européen de solidarité)',
                        'service_civique' => 'Faire un service civique', 'infos_mob' => 'Obtenir des informations sur la mobilité',
                        'cours_lv' => 'Activités autour des langues vivantes', 'atelier_num' => 'Participer à un atelier numérique',
                        'stage_wipsee' => 'Effectuer un stage chez Wipsee', 'projet_perso' => 'Réaliser un projet personnel',
                        'jeunes_ambassadeurs' => 'Intégrer les Jeunes Ambassadeurs Wipsee', 'benevole' => 'Devenir bénévole',
                        'autres' => 'Découvrir d’autres opportunités', 'autre' => 'Autre',
                    ]],
                    ['cle' => 'commentaire', 'label' => 'Disponibilités ou précisions', 'type' => 'textarea', 'requis' => false, 'aide' => 'Facultatif : vos créneaux préférés, une précision…'],
                ]],
                ['titre' => 'Vous faites la demande pour votre enfant ?', 'champs' => [
                    ['cle' => 'est_parent', 'label' => 'Je suis le parent de la personne concernée', 'type' => 'case', 'requis' => false],
                    ['cle' => 'parent_email', 'label' => 'E-mail du parent', 'type' => 'email', 'requis' => ['cle' => 'est_parent', 'val' => '1'], 'si' => ['cle' => 'est_parent', 'val' => '1']],
                    ['cle' => 'parent_telephone', 'label' => 'Téléphone du parent', 'type' => 'tel', 'requis' => ['cle' => 'est_parent', 'val' => '1'], 'si' => ['cle' => 'est_parent', 'val' => '1']],
                ]],
                demandes_section_rgpd(),
            ];

        case 'mobilite':
            $lieux = [];
            foreach ($ctx['lieux'] ?? [] as $l) {
                $lieux[(string) $l['id']] = $l['nom'];
            }
            return [
                ['titre' => 'Votre projet', 'champs' => [
                    ['cle' => 'lieu_id', 'label' => 'Projet de mobilité', 'type' => 'lieu', 'requis' => true, 'options' => $lieux],
                    ...demandes_champs_offre(),
                ]],
                ['titre' => 'Vos informations', 'champs' => array_merge(demandes_champs_identite(true), [
                    ['cle' => 'adresse_residence', 'label' => 'Adresse de résidence', 'type' => 'text', 'requis' => false, 'auto' => 'street-address'],
                    ['cle' => 'ville_residence', 'label' => 'Ville', 'type' => 'text', 'requis' => false, 'auto' => 'address-level2'],
                    ['cle' => 'statut_professionnel', 'label' => 'Situation', 'type' => 'select', 'requis' => true, 'options' => [
                        'collegien' => 'Collégien·ne', 'lyceen' => 'Lycéen·ne', 'etudiant' => 'Étudiant·e', 'actif' => 'Actif·ve', 'demandeur_emploi' => 'Demandeur·se d’emploi', 'autre' => 'Autre',
                    ]],
                    ['cle' => 'niveau_etude', 'label' => 'Niveau d’études', 'type' => 'select', 'requis' => false, 'options' => [
                        'CAP_BEP' => 'Niveau 3 : CAP, BEP', 'Baccalaureat' => 'Niveau 4 : Baccalauréat', 'DEUG_BTS_DUT' => 'Niveau 5 : DEUG, BTS, DUT, DEUST',
                        'Licence_Professionnelle' => 'Niveau 6 : Licence, Licence professionnelle', 'Maitrise' => 'Niveau 6 : Maîtrise', 'Autre' => 'Autre',
                    ]],
                    ['cle' => 'bourse', 'label' => 'Êtes-vous boursier·ère ?', 'type' => 'radio', 'requis' => false, 'options' => DEMANDES_OUI_NON],
                ])],
                ['titre' => 'Informations pratiques', 'intro' => 'Ces informations restent confidentielles : elles servent uniquement à organiser votre séjour dans de bonnes conditions.', 'champs' => [
                    ['cle' => 'regime_alimentaire', 'label' => 'Régime alimentaire', 'type' => 'text', 'requis' => false, 'sensible' => true],
                    ['cle' => 'allergie', 'label' => 'Allergies', 'type' => 'text', 'requis' => false, 'sensible' => true],
                    ['cle' => 'handicap_reconnu', 'label' => 'Handicap reconnu', 'type' => 'radio', 'requis' => false, 'options' => DEMANDES_OUI_NON, 'sensible' => true],
                    ['cle' => 'besoin_specifique', 'label' => 'Besoins spécifiques', 'type' => 'textarea', 'requis' => false, 'sensible' => true],
                ]],
                ['titre' => 'Votre motivation', 'champs' => [
                    ['cle' => 'motivations', 'label' => 'Vos motivations pour participer à ce projet', 'type' => 'textarea', 'requis' => true],
                    ['cle' => 'experience_erasmus', 'label' => 'Avez-vous déjà participé à un projet Erasmus+ ou à un projet international ?', 'type' => 'textarea', 'requis' => false],
                ]],
                ['titre' => 'Partir avec un·e ami·e', 'intro' => 'Facultatif. Attention : cette personne doit, elle aussi, remplir ce formulaire.', 'champs' => [
                    ['cle' => 'ami_prenom', 'label' => 'Prénom de l’ami·e', 'type' => 'text', 'requis' => false],
                    ['cle' => 'ami_nom', 'label' => 'Nom de l’ami·e', 'type' => 'text', 'requis' => false],
                ]],
                ['titre' => 'Contact d’urgence', 'champs' => [
                    ['cle' => 'urgence_prenom', 'label' => 'Prénom', 'type' => 'text', 'requis' => true],
                    ['cle' => 'urgence_nom', 'label' => 'Nom', 'type' => 'text', 'requis' => true],
                    ['cle' => 'urgence_telephone', 'label' => 'Téléphone', 'type' => 'tel', 'requis' => true],
                    ['cle' => 'urgence_email', 'label' => 'E-mail', 'type' => 'email', 'requis' => true],
                    ['cle' => 'urgence_lien', 'label' => 'Lien avec vous (parent, famille, ami·e, professeur…)', 'type' => 'text', 'requis' => true],
                ]],
                ['titre' => 'Responsable légal', 'intro' => 'Obligatoire si vous avez moins de 18 ans.', 'si' => 'mineur', 'champs' => [
                    ['cle' => 'legal_nom', 'label' => 'Nom et prénom', 'type' => 'text', 'requis' => 'mineur'],
                    ['cle' => 'legal_email', 'label' => 'E-mail', 'type' => 'email', 'requis' => 'mineur'],
                    ['cle' => 'legal_telephone', 'label' => 'Téléphone', 'type' => 'tel', 'requis' => 'mineur'],
                ]],
                ['titre' => 'Conditions de participation', 'intro' => 'Si vous êtes sélectionné·e pour participer au projet :', 'champs' => [
                    ['cle' => 'consentement_infopack', 'label' => 'J’ai lu l’infopack du projet et j’en ai pleinement pris connaissance', 'type' => 'case', 'requis' => true],
                    ['cle' => 'engagement_participation', 'label' => 'Je m’engage à participer à l’ensemble du projet (préparation au départ, évaluation, événements de valorisation)', 'type' => 'case', 'requis' => true],
                    ['cle' => 'autorisation_publication', 'label' => 'J’autorise la Maison de l’Europe des Landes et les partenaires du projet à publier photos, vidéos, podcasts et autres contenus créés dans le cadre du projet', 'type' => 'radio', 'requis' => true, 'options' => DEMANDES_OUI_NON],
                    ['cle' => 'newsletter_jeunesse', 'label' => 'Acceptez-vous d’être recontacté·e pour de futurs projets jeunesse ?', 'type' => 'radio', 'requis' => false, 'options' => DEMANDES_OUI_NON],
                ]],
                demandes_section_rgpd(),
            ];

        case 'stage':
            return [
                ['titre' => 'Vos informations', 'champs' => demandes_champs_identite(true)],
                ['titre' => 'Votre stage', 'champs' => [
                    ['cle' => 'stage_ecole', 'label' => 'École ou établissement', 'type' => 'text', 'requis' => true],
                    ['cle' => 'stage_ville', 'label' => 'Ville de l’établissement', 'type' => 'text', 'requis' => true],
                    ['cle' => 'stage_code_postal', 'label' => 'Code postal', 'type' => 'text', 'requis' => true],
                    ...demandes_champs_offre(),
                    ['cle' => 'stage_domaine', 'label' => 'Domaine du stage', 'type' => 'text', 'requis' => true],
                    ['cle' => 'stage_raison', 'label' => 'Pourquoi ce stage ?', 'type' => 'textarea', 'requis' => true],
                    ['cle' => 'stage_comment_association', 'label' => 'Comment avez-vous connu notre association ?', 'type' => 'text', 'requis' => true],
                    ['cle' => 'stage_remunere', 'label' => 'Stage rémunéré (gratification obligatoire au-delà de 2 mois)', 'type' => 'radio', 'requis' => false, 'options' => DEMANDES_OUI_NON],
                    ['cle' => 'stage_date_libre', 'label' => 'Dates à déterminer ensemble', 'type' => 'case', 'requis' => false],
                    ['cle' => 'stage_date_debut', 'label' => 'Date de début', 'type' => 'date', 'requis' => ['cle' => 'stage_date_libre', 'val' => ''], 'si' => ['cle' => 'stage_date_libre', 'val' => '']],
                    ['cle' => 'stage_date_fin', 'label' => 'Date de fin', 'type' => 'date', 'requis' => ['cle' => 'stage_date_libre', 'val' => ''], 'si' => ['cle' => 'stage_date_libre', 'val' => '']],
                    ['cle' => 'stage_duree_semaines', 'label' => 'Durée du stage (en semaines)', 'type' => 'nombre', 'requis' => false],
                ]],
                ['titre' => 'Vos documents', 'intro' => 'Au format PDF, 10 Mo maximum chacun.', 'champs' => [
                    ['cle' => 'cv', 'label' => 'CV', 'type' => 'fichier', 'requis' => true, 'pdf' => true],
                    ['cle' => 'lettre_motivation', 'label' => 'Lettre de motivation', 'type' => 'fichier', 'requis' => true, 'pdf' => true],
                ]],
                demandes_section_rgpd(),
            ];

        case 'service_civique':
            return [
                ['titre' => 'Vos informations', 'champs' => array_merge(demandes_champs_identite(true), [
                    ['cle' => 'ville', 'label' => 'Ville', 'type' => 'text', 'requis' => true, 'auto' => 'address-level2'],
                    ['cle' => 'code_postal', 'label' => 'Code postal', 'type' => 'text', 'requis' => true, 'auto' => 'postal-code'],
                    ['cle' => 'statut', 'label' => 'Situation actuelle', 'type' => 'select', 'requis' => true, 'options' => [
                        'etudiant' => 'Étudiant·e', 'demandeur_emploi' => 'Demandeur·se d’emploi', 'mission_locale' => 'Suivi·e par la mission locale', 'employe' => 'En emploi', 'autre' => 'Autre',
                    ]],
                ])],
                ['titre' => 'Votre service civique', 'champs' => [
                    ...demandes_champs_offre(),
                    ['cle' => 'motivation', 'label' => 'Quelle est votre motivation pour le service civique ?', 'type' => 'textarea', 'requis' => true, 'aide' => 'Vos motivations personnelles et vos objectifs.'],
                ]],
                ['titre' => 'Vos documents', 'intro' => 'Au format PDF, 10 Mo maximum chacun.', 'champs' => [
                    ['cle' => 'cv', 'label' => 'CV', 'type' => 'fichier', 'requis' => true, 'pdf' => true],
                    ['cle' => 'lettre_motivation', 'label' => 'Lettre de motivation (facultative)', 'type' => 'fichier', 'requis' => false, 'pdf' => true],
                ]],
                demandes_section_rgpd(),
            ];

        case 'benevolat':
            return [
                ['titre' => 'Vos informations', 'champs' => demandes_champs_identite(true)],
                ['titre' => 'Votre bénévolat', 'champs' => [
                    ...demandes_champs_offre(),
                    ['cle' => 'motivation', 'label' => 'Pourquoi souhaitez-vous faire du bénévolat ?', 'type' => 'textarea', 'requis' => true, 'aide' => 'Ce qui vous motive et vos objectifs personnels.'],
                    ['cle' => 'activites', 'label' => 'Quels types d’activités ou domaines vous intéressent ?', 'type' => 'textarea', 'requis' => true],
                    ['cle' => 'competences', 'label' => 'Quelles compétences avez-vous ou souhaitez-vous développer ?', 'type' => 'textarea', 'requis' => true],
                ]],
                demandes_section_rgpd(),
            ];
    }
    return [];
}

/** Liste à plat des champs d'un type (cle => définition). */
function demandes_champs(string $type, array $ctx = []): array
{
    $out = [];
    foreach (demandes_sections($type, $ctx) as $s) {
        foreach ($s['champs'] as $c) {
            $out[$c['cle']] = $c;
        }
    }
    return $out;
}

/**
 * Pièces demandées à l'étape 2 : [cle => obligatoire].
 * Règles reprises de wipseeconnect (formulaire_etape2.php).
 */
function demandes_documents_requis(array $d): array
{
    $mineur = demandes_est_mineur($d['date_naissance'] ?? '');
    switch ($d['type']) {
        case 'mobilite':
            $lieu = demandes_lieu((int) ($d['donnees']['lieu_id'] ?? 0));
            $r = ['carte_id' => true, 'attestation_assurance' => true, 'carte_vitale' => false, 'rib' => (bool) ($lieu['discover_eu'] ?? false)];
            if ($mineur) {
                $r['autorisation_territoire'] = true;
                $r['id_parent'] = true;
            }
            return $r;
        case 'stage':
        case 'service_civique':
            return ['carte_id' => true, 'carte_vitale' => true, 'rib' => true, 'attestation_assurance' => true];
        case 'benevolat':
            return ['cv' => true, 'carte_id' => true, 'carte_vitale' => true, 'rib' => true, 'attestation_assurance' => true];
    }
    return [];
}
