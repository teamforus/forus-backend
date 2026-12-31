<?php

return [
    'organization' => [
        'title' => 'Organisatiegegevens',
        'description' => 'Een logo en website maken de organisatie herkenbaar voor personen en fondsen. Het btw-nummer hoort op de factuur.',
        'button' => 'Gegevens aanvullen',
        'points' => [
            'logo' => 'Voeg een logo toe aan de organisatie',
            'website' => 'Vul de website van de organisatie in',
            'btw' => 'Vul het btw-nummer van de organisatie in',
        ],
    ],
    'offices' => [
        'title' => 'Maak een vestiging',
        'description' => 'Een vestigingsadres is nodig voordat je je kunt aanmelden bij een fonds.',
        'button' => 'Vestiging aanmaken',
        'points' => [
            'office' => 'Maak minimaal 1 vestiging aan',
        ],
    ],
    'employees' => [
        'title' => 'Voeg medewerkers toe en controleer de rechten',
        'description' => 'Een collega kan pas meewerken met de juiste rol, zoals beheerder of kassa.',
        'button' => 'Medewerkers toevoegen',
        'points' => [
            'employee' => 'Nodig minimaal 1 medewerker uit',
        ],
    ],
    'products' => [
        'title' => 'Maak een aanbieding',
        'description' => 'Een aanbieding is wat personen kunnen kiezen. Een afbeelding maakt die herkenbaar.',
        'button' => 'Aanbieding aanmaken',
        'points' => [
            'product' => 'Maak minimaal 1 aanbieding',
            'photos' => 'Geef elke aanbieding een afbeelding',
        ],
    ],
    'app' => [
        'title' => 'Download de Forus Aanbieder app',
        'description' => 'Met de app ontvang je een betaling aan de kassa. Test dat eerst met een testbetaling.',
        'button' => 'Download de app',
        'points' => [
            'download' => 'Download de app',
            'demo_transaction' => 'Doe een testbetaling met de app',
        ],
    ],
    'funds' => [
        'title' => 'Meld je aan bij een fonds',
        'description' => 'Personen kunnen bij je betalen zodra een fonds de aanmelding heeft goedgekeurd.',
        'button' => 'Aanmelden',
        'points' => [
            'applied' => 'Meld je aan bij minimaal 1 fonds',
            'accepted' => 'Ontvang goedkeuring van minimaal 1 fonds',
        ],
    ],
    'fund_products' => [
        'title' => 'Maak een aanbieding voor de fondsen die dat vragen',
        'description' => 'Deze fondsen vragen minimaal één aanbieding. Eén aanbieding geldt voor allemaal.',
        'button' => 'Aanbod toevoegen',
        'points' => [
            'fund' => ':fund vraagt minimaal 1 aanbieding',
        ],
    ],
];
