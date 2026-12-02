<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoUserSeeder extends Seeder
{
    public const PASSWORD = 'Demo@12345';

    /**
     * Manager and staff roster. Keyed so every other demo seeder can resolve a
     * person with DemoUserSeeder::user('sales_exec').
     *
     * @var array<string, array{name: string, email: string, department: string, designation: string, role: string, manager: string|null}>
     */
    public const ROSTER = [
        'sales_manager' => [
            'name' => 'Rahul Sharma',
            'email' => 'rahul.sharma@demo.iconicpages.com',
            'department' => 'sales',
            'designation' => 'Manager',
            'role' => 'sales_manager',
            'manager' => null,
        ],
        'marketing_manager' => [
            'name' => 'Priya Verma',
            'email' => 'priya.verma@demo.iconicpages.com',
            'department' => 'marketing',
            'designation' => 'Marketing Manager',
            'role' => 'marketing_manager',
            'manager' => null,
        ],
        'development_manager' => [
            'name' => 'Arjun Mehta',
            'email' => 'arjun.mehta@demo.iconicpages.com',
            'department' => 'development',
            'designation' => 'Manager',
            'role' => 'development_manager',
            'manager' => null,
        ],
        'hr_manager' => [
            'name' => 'Sneha Kapoor',
            'email' => 'sneha.kapoor@demo.iconicpages.com',
            'department' => 'hr',
            'designation' => 'Manager',
            'role' => 'hr_manager',
            'manager' => null,
        ],
        'sales_exec' => [
            'name' => 'Aisha Khan',
            'email' => 'aisha.khan@demo.iconicpages.com',
            'department' => 'sales',
            'designation' => 'Business Executive',
            'role' => 'sales',
            'manager' => 'sales_manager',
        ],
        'sales_tl' => [
            'name' => 'Vikram Singh',
            'email' => 'vikram.singh@demo.iconicpages.com',
            'department' => 'sales',
            'designation' => 'TL',
            'role' => 'sales',
            'manager' => 'sales_manager',
        ],
        'sales_intern' => [
            'name' => 'Rohan Patel',
            'email' => 'rohan.patel@demo.iconicpages.com',
            'department' => 'sales',
            'designation' => 'Intern',
            'role' => 'sales',
            'manager' => 'sales_manager',
        ],
        'marketing_exec' => [
            'name' => 'Neha Joshi',
            'email' => 'neha.joshi@demo.iconicpages.com',
            'department' => 'marketing',
            'designation' => 'Marketing Executive',
            'role' => 'marketing',
            'manager' => 'marketing_manager',
        ],
        'marketing_intern' => [
            'name' => 'Karan Malhotra',
            'email' => 'karan.malhotra@demo.iconicpages.com',
            'department' => 'marketing',
            'designation' => 'Marketing Intern',
            'role' => 'marketing',
            'manager' => 'marketing_manager',
        ],
        'dev_senior' => [
            'name' => 'Dev Sharma',
            'email' => 'dev.sharma@demo.iconicpages.com',
            'department' => 'development',
            'designation' => 'Senior Software Developer',
            'role' => 'development',
            'manager' => 'development_manager',
        ],
        'dev_mid' => [
            'name' => 'Ananya Iyer',
            'email' => 'ananya.iyer@demo.iconicpages.com',
            'department' => 'development',
            'designation' => 'Software Developer',
            'role' => 'development',
            'manager' => 'development_manager',
        ],
        'dev_intern' => [
            'name' => 'Sameer Gupta',
            'email' => 'sameer.gupta@demo.iconicpages.com',
            'department' => 'development',
            'designation' => 'Intern',
            'role' => 'development',
            'manager' => 'development_manager',
        ],
        'hr_exec' => [
            'name' => 'Pooja Nair',
            'email' => 'pooja.nair@demo.iconicpages.com',
            'department' => 'hr',
            'designation' => 'HR Executive',
            'role' => 'hr',
            'manager' => 'hr_manager',
        ],
    ];

    public static function email(string $key): string
    {
        return self::ROSTER[$key]['email'];
    }

    public static function user(string $key): ?User
    {
        return User::where('email', self::email($key))->first();
    }

    public function run(): void
    {
        $this->seedDepartments();

        foreach (self::ROSTER as $key => $person) {
            $user = User::updateOrCreate(
                ['email' => $person['email']],
                [
                    'name' => $person['name'],
                    'password' => Hash::make(self::PASSWORD),
                    'department' => $person['department'],
                    'designation' => $person['designation'],
                    'is_active' => true,
                ]
            );

            if (empty($user->emp_id)) {
                $user->forceFill(['emp_id' => User::nextEmpId()])->saveQuietly();
            }

            if ($user->rbacRoleName() !== $person['role']) {
                $user->assignRbacRole($person['role']);
            }
        }

        foreach (self::ROSTER as $key => $person) {
            if ($person['manager'] === null) {
                continue;
            }

            $user = self::user($key);
            $manager = self::user($person['manager']);

            if ($user && $manager && (int) $user->manager_id !== (int) $manager->id) {
                $user->forceFill(['manager_id' => $manager->id])->saveQuietly();
            }
        }

        $this->assignDepartmentManagers();
    }

    protected function seedDepartments(): void
    {
        $designations = [
            'sales' => [
                'intern' => 'Intern',
                'business executive' => 'Business Executive',
                'tl' => 'TL',
                'manager' => 'Manager',
            ],
            'marketing' => [
                'marketing intern' => 'Marketing Intern',
                'marketing executive' => 'Marketing Executive',
                'marketing manager' => 'Marketing Manager',
            ],
            'development' => [
                'intern' => 'Intern',
                'software developer' => 'Software Developer',
                'senior software developer' => 'Senior Software Developer',
                'team leader' => 'Team Leader',
                'manager' => 'Manager',
            ],
            'hr' => [
                'hr executive' => 'HR Executive',
                'manager' => 'Manager',
            ],
        ];

        $descriptions = [
            'sales' => 'Lead generation, follow-ups, client conversion and account ownership.',
            'marketing' => 'Social media content, brand campaigns and client reporting.',
            'development' => 'Web development, integrations and platform maintenance.',
            'hr' => 'People operations, attendance, payroll and employee engagement.',
        ];

        foreach ($designations as $name => $options) {
            Department::updateOrCreate(
                ['name' => $name],
                [
                    'description' => $descriptions[$name],
                    'designations' => $options,
                    'is_active' => true,
                ]
            );
        }
    }

    protected function assignDepartmentManagers(): void
    {
        $map = [
            'sales' => 'sales_manager',
            'marketing' => 'marketing_manager',
            'development' => 'development_manager',
            'hr' => 'hr_manager',
        ];

        foreach ($map as $department => $managerKey) {
            $manager = self::user($managerKey);
            $dept = Department::where('name', $department)->first();

            if ($dept && $manager && (int) $dept->manager_id !== (int) $manager->id) {
                $dept->forceFill(['manager_id' => $manager->id])->saveQuietly();
            }
        }
    }
}