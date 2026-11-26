<?php
/**
 * includes/compat.php — flatmate compatibility score (0–100).
 * Compares a seeker's User_Preferences + gender against a room's rules.
 */
declare(strict_types=1);

function compatibility(?array $pref, string $seekerGender, array $room): array
{
    if (!$pref) {
        return ['score' => null, 'checks' => []];
    }

    $checks = [];
    $add = function (string $label, int $weight, bool $ok, string $detail) use (&$checks) {
        $checks[] = compact('label', 'weight', 'ok', 'detail');
    };

    $rent = (float)$room['monthly_rent'];
    $add('Budget', 30,
        $rent >= (float)$pref['budget_min'] && $rent <= (float)$pref['budget_max'],
        money($rent) . ' vs your ' . money($pref['budget_min']) . '–' . money($pref['budget_max']));

    $add('Gender preference', 20,
        $room['gender_pref'] === 'Any' || $room['gender_pref'] === $seekerGender,
        'Room: ' . $room['gender_pref'] . ', you: ' . $seekerGender);

    $add('Smoking', 15,
        !$pref['smoker'] || (bool)$room['smoking_allowed'],
        $room['smoking_allowed'] ? 'Allowed' : 'Not allowed');

    $add('Pets', 10,
        !$pref['has_pets'] || (bool)$room['pets_allowed'],
        $room['pets_allowed'] ? 'Allowed' : 'Not allowed');

    $add('Food', 15,
        $room['food_pref'] === 'Any' || $pref['food_pref'] === 'Any' || $room['food_pref'] === $pref['food_pref'],
        'Room: ' . $room['food_pref'] . ', you: ' . $pref['food_pref']);

    $moveIn = $pref['move_in_date'];
    $add('Move-in date', 10,
        !$moveIn || $moveIn >= $room['available_from'],
        'Available ' . $room['available_from'] . ($moveIn ? ', you want ' . $moveIn : ''));

    $score = array_sum(array_map(fn($c) => $c['ok'] ? $c['weight'] : 0, $checks));
    return ['score' => $score, 'checks' => $checks];
}