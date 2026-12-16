<?php

return [

    'account_activated' => [
        'subject' => 'Je Haven-account is geactiveerd',
        'greeting' => 'Hoi :name,',
        'body' => 'Je Haven-account is geactiveerd. Je kunt nu inloggen en reserveringen maken.',
    ],

    'reservation_confirmed' => [
        'subject' => 'Reservering bevestigd: :room',
        'greeting' => 'Hoi :name,',
        'body' => 'Je reservering voor :room is bevestigd.',
        'when' => 'Wanneer',
    ],

    'reservation_cancelled' => [
        'subject' => 'Reservering geannuleerd: :room',
        'greeting' => 'Hoi :name,',
        'body' => 'Je reservering voor :room is geannuleerd.',
        'when' => 'Gepland voor',
    ],

    'reservation_check_rejected' => [
        'subject' => 'Je in-/uitcheckfoto is nog niet goedgekeurd: :room',
        'greeting' => 'Hoi :name,',
        'body' => 'Je :type-foto voor :room is niet goedgekeurd.',
        'reason' => 'Reden',
        'shared_with_vestide' => "Uitchecks en de bijbehorende foto's worden gedeeld met Vestide, je verhuurder, zodat zij kunnen bijhouden hoe de gedeelde ruimtes worden achtergelaten.",
        'type' => [
            'check_in' => 'incheck',
            'check_out' => 'uitcheck',
        ],
    ],

    'membership_status_changed' => [
        'subject' => 'Je lidmaatschap is nu :status',
        'greeting' => 'Hoi :name,',
        'body' => 'De status van je Haven-lidmaatschap is gewijzigd naar :status.',
        'status' => [
            'pending' => 'in behandeling',
            'active' => 'actief',
            'suspended' => 'opgeschort',
            'ended' => 'beëindigd',
        ],
    ],

    'privacy_policy_updated' => [
        'subject' => 'Ons privacybeleid is gewijzigd',
        'greeting' => 'Hoi :name,',
        'body' => 'We hebben ons privacybeleid aangepast. Bekijk de nieuwe versie en accepteer deze de volgende keer dat je inlogt om Haven te blijven gebruiken.',
        'action' => 'Bekijk het privacybeleid',
    ],

    'resident_moved_out' => [
        'subject' => 'Je Haven-account wordt verwijderd',
        'greeting' => 'Hoi :name,',
        'body' => 'Volgens onze gegevens woon je niet meer in Haven, dus is je Haven-account gesloten. Bedankt dat je deel uitmaakte van de community!',
        'deletion' => 'Op :date verwijderen we je account en persoonsgegevens definitief. Je eerdere reserveringen bewaren we alleen als anonieme statistiek.',
        'beneficiary' => 'Wil je betrokken blijven bij Haven? Log dan vóór :date in en meld je op je profiel aan als begunstiger. Je gegevens blijven dan bewaard zolang je begunstiger bent.',
        'mistake' => 'Woon je hier nog wel? Dan is dit een vergissing - beantwoord deze mail vóór :date en we lossen het op.',
    ],

    'account_deleted' => [
        'subject' => 'Je Haven-account wordt verwijderd',
        'greeting' => 'Hoi :name,',
        'body' => 'Je hebt gevraagd om je Haven-account te verwijderen. Je account is nu gesloten en je kunt de app niet meer gebruiken.',
        'deletion' => 'Op :date verwijderen we je account en persoonsgegevens definitief. Je eerdere reserveringen bewaren we alleen als anonieme statistiek.',
        'mistake' => 'Was dit niet de bedoeling? Beantwoord deze mail vóór :date, dan zetten we je account terug.',
    ],

    'activity_waitlist_promoted' => [
        'subject' => 'Er is een plek voor je: :activity',
        'greeting' => 'Hoi :name,',
        'body' => 'Er is een plek vrijgekomen bij :activity. Je stond op de wachtlijst en bent nu aangemeld.',
        'when' => 'Wanneer',
        'cancel_hint' => 'Kun je toch niet? Meld je dan af in de app, zodat de volgende op de wachtlijst je plek krijgt.',
    ],

    'footer' => 'Haven Community',

];
