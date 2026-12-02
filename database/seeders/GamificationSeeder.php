<?php

namespace Database\Seeders;

use App\Gamification\Achievements\Models\Achievement;
use App\Gamification\Frames\Models\AvatarFrame;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GamificationSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $this->seedFrames();
            $this->seedAchievements();
        });
    }

    protected function seedFrames(): void
    {
        $frames = [
            [
                'name' => 'Iron',
                'slug' => 'iron',
                'description' => 'The professional starting frame for every employee, intern and manager.',
                'rarity' => 'iron',
                'category' => 'progression',
                'visual_preset' => 'iron',
                'color_config' => ['primary' => '#8B95A5', 'secondary' => '#5F6B7A', 'glow' => '#8B95A5'],
                'effect_config' => ['static'],
                'unlock_type' => 'default',
                'unlock_conditions' => ['type' => 'default'],
                'is_permanent' => true,
                'is_default' => true,
                'sort_order' => 1,
            ],
            [
                'name' => 'Bronze',
                'slug' => 'bronze',
                'description' => 'Earned through early verified task and achievement milestones.',
                'rarity' => 'bronze',
                'category' => 'progression',
                'visual_preset' => 'bronze',
                'color_config' => ['primary' => '#CD7F32', 'secondary' => '#8C4F1D', 'glow' => '#CD7F32'],
                'effect_config' => ['metallic'],
                'unlock_type' => 'criteria',
                'unlock_conditions' => ['any' => [
                    ['type' => 'achievement_count', 'count' => 2],
                    ['type' => 'verified_task_count', 'count' => 10],
                ]],
                'is_permanent' => true,
                'sort_order' => 2,
            ],
            [
                'name' => 'Silver',
                'slug' => 'silver',
                'description' => 'Recognizes consistent completion, quality and deadline reliability.',
                'rarity' => 'silver',
                'category' => 'progression',
                'visual_preset' => 'silver',
                'color_config' => ['primary' => '#C0C0C0', 'secondary' => '#7C8592', 'glow' => '#D9DEE7'],
                'effect_config' => ['metallic', 'shimmer'],
                'unlock_type' => 'criteria',
                'unlock_conditions' => ['all' => [
                    ['type' => 'verified_task_count', 'count' => 20],
                    ['type' => 'on_time_completion_rate', 'min' => 80, 'minimum_tasks' => 10],
                    ['type' => 'consistent_performance_periods', 'count' => 2, 'min_score' => 70],
                ]],
                'is_permanent' => true,
                'sort_order' => 3,
            ],
            [
                'name' => 'Gold',
                'slug' => 'gold',
                'description' => 'A premium frame for high performance, prestigious achievements or Monthly Top 10.',
                'rarity' => 'gold',
                'category' => 'progression',
                'visual_preset' => 'gold',
                'color_config' => ['primary' => '#E5B84C', 'secondary' => '#A56B12', 'glow' => '#F6D779'],
                'effect_config' => ['metallic', 'glow'],
                'unlock_type' => 'criteria',
                'unlock_conditions' => ['any' => [
                    ['type' => 'performance_score', 'min' => 85],
                    ['type' => 'ranking_top', 'period_type' => 'monthly', 'max_rank' => 10],
                    ['type' => 'achievement_count', 'count' => 5],
                ]],
                'is_permanent' => true,
                'sort_order' => 4,
            ],
            [
                'name' => 'Platinum',
                'slug' => 'platinum',
                'description' => 'Reserved for sustained elite performance and high-level achievements.',
                'rarity' => 'platinum',
                'category' => 'progression',
                'visual_preset' => 'platinum',
                'color_config' => ['primary' => '#E5E4E2', 'secondary' => '#8FA3B8', 'glow' => '#D8F3FF'],
                'effect_config' => ['gradient', 'glow'],
                'unlock_type' => 'criteria',
                'unlock_conditions' => ['all' => [
                    ['type' => 'performance_score', 'min' => 90],
                    ['type' => 'consistent_performance_periods', 'count' => 3, 'min_score' => 80],
                    ['type' => 'achievement_count', 'count' => 8],
                ]],
                'is_permanent' => true,
                'sort_order' => 5,
            ],
            [
                'name' => 'Diamond',
                'slug' => 'diamond',
                'description' => 'An elite crystal frame for Quarterly Top 3 and exceptional recognition.',
                'rarity' => 'diamond',
                'category' => 'progression',
                'visual_preset' => 'diamond',
                'color_config' => ['primary' => '#65D8FF', 'secondary' => '#3977B8', 'glow' => '#9BEEFF'],
                'effect_config' => ['gradient', 'glow', 'shimmer'],
                'unlock_type' => 'criteria',
                'unlock_conditions' => ['any' => [
                    ['type' => 'ranking_top', 'period_type' => 'quarterly', 'max_rank' => 3],
                    ['type' => 'achievement_slug', 'slug' => 'project_master'],
                    ['type' => 'recognition_type', 'types' => ['employee_of_year']],
                ]],
                'is_permanent' => true,
                'sort_order' => 6,
            ],
            [
                'name' => 'Legendary',
                'slug' => 'legendary',
                'description' => 'The rarest frame, reserved for exceptional company recognition and exclusive achievements.',
                'rarity' => 'legendary',
                'category' => 'progression',
                'visual_preset' => 'legendary',
                'color_config' => ['primary' => '#B77BFF', 'secondary' => '#E5B84C', 'glow' => '#D7A8FF'],
                'effect_config' => ['gradient', 'glow', 'particle', 'ornament'],
                'unlock_type' => 'exclusive',
                'unlock_conditions' => ['any' => [
                    ['type' => 'recognition_type', 'types' => ['employee_of_year']],
                    ['type' => 'manual_admin'],
                ]],
                'is_permanent' => true,
                'sort_order' => 7,
            ],
        ];

        $achievementFrames = [
            'task-crusher' => ['Task Crusher', 'task_crusher', 'bronze', 'metallic'],
            'deadline-guardian' => ['Deadline Guardian', 'deadline_guardian', 'silver', 'shimmer'],
            'project-master' => ['Project Master', 'project_master', 'gold', 'glow'],
            'quality-master' => ['Quality Master', 'quality_master', 'platinum', 'gradient'],
            'innovation-champion' => ['Innovation Champion', 'innovation_champion', 'diamond', 'particle'],
            'collaboration-hero' => ['Collaboration Hero', 'collaboration_hero', 'gold', 'ornament'],
        ];

        $sort = 20;
        foreach ($achievementFrames as $slug => [$name, $achievement, $rarity, $effect]) {
            $frames[] = [
                'name' => $name,
                'slug' => $slug,
                'description' => "Awarded for earning the {$name} achievement.",
                'rarity' => $rarity,
                'category' => 'achievement',
                'visual_preset' => 'achievement',
                'color_config' => ['primary' => config("gamification.rarity_colors.{$rarity}"), 'secondary' => '#4B5563'],
                'effect_config' => [$effect],
                'unlock_type' => 'achievement',
                'unlock_conditions' => ['type' => 'achievement_slug', 'slug' => $achievement],
                'is_permanent' => true,
                'sort_order' => $sort++,
            ];
        }

        $careerFrames = [
            'career-intern' => ['Intern', 'intern', 'iron'],
            'career-junior-specialist' => ['Junior Specialist', 'junior specialist', 'bronze'],
            'career-specialist' => ['Specialist', 'specialist', 'silver'],
            'career-senior-specialist' => ['Senior Specialist', 'senior specialist', 'gold'],
            'career-team-leader' => ['Team Leader', 'team leader', 'gold'],
            'career-manager' => ['Manager', 'manager', 'platinum'],
            'career-department-leader' => ['Department Leader', 'department leader', 'diamond'],
        ];

        foreach ($careerFrames as $slug => [$name, $level, $rarity]) {
            $frames[] = [
                'name' => $name,
                'slug' => $slug,
                'description' => "Career identity frame for the {$name} level.",
                'rarity' => $rarity,
                'category' => 'career',
                'visual_preset' => 'career',
                'color_config' => ['primary' => config("gamification.rarity_colors.{$rarity}"), 'secondary' => '#374151'],
                'effect_config' => ['static', 'ornament'],
                'unlock_type' => 'career',
                'unlock_conditions' => ['type' => 'career_level', 'value' => $level],
                'is_permanent' => true,
                'sort_order' => $sort++,
            ];
        }

        $eventFrames = [
            'event-monthly-challenge-winner' => 'Monthly Challenge Winner',
            'event-seasonal-champion' => 'Seasonal Champion',
            'event-special-company' => 'Special Company Event',
            'event-annual-celebration' => 'Annual Celebration',
            'event-innovation-week-winner' => 'Innovation Week Winner',
            'event-project-launch-champion' => 'Project Launch Champion',
        ];

        foreach ($eventFrames as $slug => $name) {
            $frames[] = [
                'name' => $name,
                'slug' => $slug,
                'description' => 'Limited-availability event frame template.',
                'rarity' => 'gold',
                'category' => 'event',
                'visual_preset' => 'event',
                'color_config' => ['primary' => '#E5B84C', 'secondary' => '#7C3AED'],
                'effect_config' => ['glow', 'ornament'],
                'unlock_type' => 'event',
                'unlock_conditions' => ['type' => 'event_window'],
                'is_permanent' => false,
                'duration_days' => 30,
                'is_active' => false,
                'sort_order' => $sort++,
            ];
        }

        $recognitionFrames = [
            'recognition-monthly-champion' => ['Monthly Champion', 'monthly_champion', 'gold', ['glow', 'crown']],
            'recognition-quarterly-champion' => ['Quarterly Champion', 'quarterly_champion', 'platinum', ['gradient', 'glow', 'crown']],
            'recognition-top-3' => ['Top 3 Recognition', 'top_3', 'gold', ['glow', 'ornament']],
            'recognition-rising-star' => ['Rising Star', 'rising_star', 'diamond', ['shimmer', 'ornament']],
            'recognition-team-champion' => ['Team Champion', 'team_champion', 'silver', ['metallic', 'crown']],
            'recognition-employee-of-year' => ['Employee of the Year', 'employee_of_year', 'legendary', ['gradient', 'glow', 'particle', 'crown']],
            'recognition-event' => ['Special Recognition', 'event', 'gold', ['glow', 'ornament']],
        ];

        foreach ($recognitionFrames as $slug => [$name, $type, $rarity, $effects]) {
            $frames[] = [
                'name' => $name,
                'slug' => $slug,
                'description' => "Temporary recognition overlay for {$name}.",
                'rarity' => $rarity,
                'category' => 'recognition',
                'visual_preset' => 'recognition',
                'color_config' => ['primary' => config("gamification.rarity_colors.{$rarity}"), 'secondary' => '#FDE68A'],
                'effect_config' => $effects,
                'unlock_type' => 'recognition',
                'unlock_conditions' => ['type' => 'recognition_type', 'types' => [$type]],
                'is_permanent' => false,
                'duration_days' => config("gamification.recognition_frames.{$type}.days"),
                'sort_order' => $sort++,
            ];
        }

        foreach ($frames as $frame) {
            AvatarFrame::firstOrCreate(['slug' => $frame['slug']], $frame);
        }
    }

    protected function seedAchievements(): void
    {
        $achievements = [
            ['slug' => 'first_steps', 'name' => 'First Steps', 'description' => 'Complete your first verified task.', 'category' => 'task', 'rarity' => 'bronze', 'criteria' => ['type' => 'verified_task_count', 'count' => 1]],
            ['slug' => 'task_crusher', 'name' => 'Task Crusher', 'description' => 'Complete 10 verified tasks.', 'category' => 'task', 'rarity' => 'bronze', 'criteria' => ['type' => 'verified_task_count', 'count' => 10]],
            ['slug' => 'deadline_guardian', 'name' => 'Deadline Guardian', 'description' => 'Maintain a 90% on-time completion rate across at least 5 verified tasks.', 'category' => 'deadline', 'rarity' => 'silver', 'criteria' => ['type' => 'on_time_completion_rate', 'min' => 90, 'minimum_tasks' => 5]],
            ['slug' => 'quality_master', 'name' => 'Quality Master', 'description' => 'Maintain a 90% approval rate across at least 5 reviewed tasks.', 'category' => 'quality', 'rarity' => 'gold', 'criteria' => ['type' => 'quality_approval_rate', 'min' => 90, 'minimum_tasks' => 5]],
            ['slug' => 'high_priority', 'name' => 'High Priority Hero', 'description' => 'Complete 3 high, critical or urgent priority tasks.', 'category' => 'task', 'rarity' => 'silver', 'criteria' => ['type' => 'priority_task_count', 'count' => 3, 'priorities' => ['high', 'critical', 'urgent']]],
            ['slug' => 'collaboration_hero', 'name' => 'Collaboration Hero', 'description' => 'Contribute to 3 verified tasks as a collaborator.', 'category' => 'collaboration', 'rarity' => 'gold', 'criteria' => ['type' => 'collaboration_task_count', 'count' => 3]],
            ['slug' => 'project_master', 'name' => 'Project Master', 'description' => 'Complete 25 verified tasks.', 'category' => 'task', 'rarity' => 'platinum', 'criteria' => ['type' => 'verified_task_count', 'count' => 25]],
            ['slug' => 'innovation_champion', 'name' => 'Innovation Champion', 'description' => 'Awarded for exceptional innovation and business contribution.', 'category' => 'recognition', 'rarity' => 'legendary', 'criteria' => ['type' => 'manual_admin']],
        ];

        foreach ($achievements as $index => $achievement) {
            Achievement::firstOrCreate(['slug' => $achievement['slug']], array_merge($achievement, [
                'rules_version' => 1,
                'is_active' => true,
                'sort_order' => $index + 1,
            ]));
        }
    }
}
