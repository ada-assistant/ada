<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use App\Memory\MatchVerdict;

/*
 * Anonymised pairs of facts: [new text, existing fact, what FactMatcher must answer]. The tuning
 * corpus of FactMatcher — a threshold or a stem rule is changed against these, not by intuition.
 */
return [
    'identical' => ['Possède une Golf de 2017', 'Possède une Golf de 2017', MatchVerdict::SAME],
    'case and punctuation' => ['Possède une Golf de 2017.', 'possède une golf de 2017', MatchVerdict::SAME],
    'spelled-out number' => ['A deux enfants', 'A 2 enfants', MatchVerdict::SAME],
    'conjugation' => ['Possède une Golf', 'Possédait une Golf', MatchVerdict::SAME],
    'plural' => ['Aime les chats', 'Aime le chat', MatchVerdict::SAME],
    'paraphrase with another verb' => ['Possède une Golf de 2017', 'A une Volkswagen Golf 2017', MatchVerdict::CLOSE],
    'less than what is known' => ['Possède une Golf', 'Possède une Golf de 2017 qui a 120 000 km', MatchVerdict::COVERED],
    'more than what is known' => ['Possède une Golf de 2017 qui a 120 000 km', 'Possède une Golf', MatchVerdict::COVERS],
    'english, less' => ['Uses Lightroom', 'Uses Lightroom to edit his photos', MatchVerdict::COVERED],
    'curly apostrophe' => ['Pratique l’équitation', "Pratique l'équitation depuis trois ans", MatchVerdict::COVERED],
    'negation, new is positive' => ['Aime le café', "N'aime pas le café", MatchVerdict::DISTINCT],
    'negation, new is negative' => ["N'aime pas le café", 'Aime le café', MatchVerdict::DISTINCT],
    'english negation' => ['Likes coffee', "Doesn't like coffee", MatchVerdict::DISTINCT],
    'false friend: two cars' => ['Possède une Seat Ateca', 'Possède une Seat Ibiza', MatchVerdict::DISTINCT],
    'false friend: two cities' => ['Habite à Paris avec sa femme', 'Habite à Lyon avec sa femme', MatchVerdict::DISTINCT],
    'another number' => ['A deux enfants', 'A trois enfants', MatchVerdict::DISTINCT],
    'another year' => ['Possède une Golf de 2017', 'Possède une Golf de 2018', MatchVerdict::DISTINCT],
    'same subject, other matter' => ['Possède une Golf de 2017', 'Prévoit de revendre sa Golf', MatchVerdict::DISTINCT],
    'nothing in common' => ['A une fille de 4 ans', 'Travaille chez un éditeur de logiciels', MatchVerdict::DISTINCT],
    'only stop words, identical' => ['Il est de la', 'Il est de la', MatchVerdict::SAME],
    'only stop words, different' => ['Il est de', 'Elle est une', MatchVerdict::DISTINCT],
    'empty' => ['', 'Possède une Golf', MatchVerdict::DISTINCT],
];
