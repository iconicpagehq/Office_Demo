<?php

return [
    'rarity_colors' => [
        'iron' => '#8B95A5',
        'bronze' => '#CD7F32',
        'silver' => '#C0C0C0',
        'gold' => '#E5B84C',
        'platinum' => '#E5E4E2',
        'diamond' => '#65D8FF',
        'legendary' => '#B77BFF',
    ],

    'rarity_rank' => [
        'iron' => 1,
        'bronze' => 2,
        'silver' => 3,
        'gold' => 4,
        'platinum' => 5,
        'diamond' => 6,
        'legendary' => 7,
    ],

    'effects' => [
        'static',
        'glow',
        'gradient',
        'metallic',
        'pulse',
        'shimmer',
        'particle',
        'crown',
        'ornament',
    ],

    'visual_presets' => [
        'iron' => 'Iron',
        'bronze' => 'Bronze',
        'silver' => 'Silver',
        'gold' => 'Gold',
        'platinum' => 'Platinum',
        'diamond' => 'Diamond',
        'legendary' => 'Legendary',
        'achievement' => 'Achievement',
        'career' => 'Career',
        'event' => 'Event',
        'recognition' => 'Recognition',
    ],

    'career_levels' => [
        'intern' => ['label' => 'Intern', 'frame' => 'career-intern'],
        'junior specialist' => ['label' => 'Junior Specialist', 'frame' => 'career-junior-specialist'],
        'specialist' => ['label' => 'Specialist', 'frame' => 'career-specialist'],
        'senior specialist' => ['label' => 'Senior Specialist', 'frame' => 'career-senior-specialist'],
        'team leader' => ['label' => 'Team Leader', 'frame' => 'career-team-leader'],
        'manager' => ['label' => 'Manager', 'frame' => 'career-manager'],
        'department leader' => ['label' => 'Department Leader', 'frame' => 'career-department-leader'],
    ],

    'recognition_frames' => [
        'monthly_champion' => ['frame' => 'recognition-monthly-champion', 'days' => 31],
        'quarterly_champion' => ['frame' => 'recognition-quarterly-champion', 'days' => 92],
        'top_3' => ['frame' => 'recognition-top-3', 'days' => 31],
        'rising_star' => ['frame' => 'recognition-rising-star', 'days' => 31],
        'team_champion' => ['frame' => 'recognition-team-champion', 'days' => 31],
        'employee_of_year' => ['frame' => 'recognition-employee-of-year', 'days' => 366],
        'event' => ['frame' => 'recognition-event', 'days' => 30],
    ],

    'recognition_priority' => [
        'employee_of_year' => 100,
        'quarterly_champion' => 90,
        'monthly_champion' => 80,
        'top_3' => 60,
        'rising_star' => 50,
        'team_champion' => 40,
        'event' => 30,
    ],

    'ranking' => [
        'minimum_verified_tasks' => 1,
        'grace_days' => 2,
        'cache_seconds' => 300,
    ],

    'auto_equip_first_unlock' => false,
];
