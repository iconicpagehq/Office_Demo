<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Brand;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Service;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Dropdown / filter metadata for the Android app. One call (`/lookups`)
 * hydrates every picker so screens do not need a request per dropdown.
 */
class LookupController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    private const LEAD_STATUSES = ['new', 'contacted', 'follow_up', 'interested', 'qualified', 'converted', 'won', 'lost'];

    public function index(Request $request)
    {
        return $this->sendResponse([
            'customers' => $this->customers(),
            'staff' => $this->staff(),
            'projects' => $this->projects(),
            'brands' => $this->brands(),
            'services' => $this->services(),
            'expense_categories' => $this->expenseCategories(),
            'enums' => $this->enumsPayload(),
        ], 'Lookups loaded.');
    }

    public function customers()
    {
        $customers = Customer::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name', 'company'])
            ->map(fn (Customer $customer) => [
                'id' => $customer->id,
                'name' => $customer->name,
                'company' => $customer->company,
            ])
            ->values();

        return $this->sendResponse($customers, 'Customers loaded.');
    }

    public function staff()
    {
        $staff = User::query()
            ->active()
            ->whereDoesntHave('roles', fn ($query) => $query->whereIn('name', [
                \App\Rbac\Rbac::ADMIN_ROLE,
                \App\Rbac\Rbac::CLIENT_REPORTING_ROLE,
            ]))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'department', 'designation', 'avatar_url'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'department' => $user->department,
                'designation' => $user->designation,
                'avatar_url' => $user->avatar_url,
            ])
            ->values();

        return $this->sendResponse($staff, 'Staff loaded.');
    }

    public function projects()
    {
        $projects = Project::query()
            ->orderBy('title')
            ->get(['id', 'title', 'status', 'customer_id'])
            ->map(fn (Project $project) => [
                'id' => $project->id,
                'title' => $project->title,
                'status' => $project->status,
                'customer_id' => $project->customer_id,
            ])
            ->values();

        return $this->sendResponse($projects, 'Projects loaded.');
    }

    public function brands()
    {
        $brands = Brand::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'customer_id', 'color', 'primary_color'])
            ->map(fn (Brand $brand) => $this->brandPayload($brand))
            ->values();

        return $this->sendResponse($brands, 'Brands loaded.');
    }

    public function services()
    {
        $services = Service::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Service $service) => $this->servicePayload($service))
            ->values();

        return $this->sendResponse($services, 'Services loaded.');
    }

    public function expenseCategories()
    {
        $categories = ExpenseCategory::query()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (ExpenseCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
            ])
            ->values();

        return $this->sendResponse($categories, 'Expense categories loaded.');
    }

    public function enums()
    {
        return $this->sendResponse($this->enumsPayload(), 'Enumerations loaded.');
    }

    private function enumsPayload(): array
    {
        return [
            'lead_statuses' => collect(self::LEAD_STATUSES)->map(fn ($status) => [
                'value' => $status,
                'label' => str_replace('_', ' ', ucfirst($status)),
            ])->values(),
            'lead_sources' => Lead::query()
                ->whereNotNull('source')
                ->distinct()
                ->orderBy('source')
                ->pluck('source')
                ->filter()
                ->values(),
            'task_statuses' => collect(Task::STATUSES)->map(fn ($label, $value) => [
                'value' => $value,
                'label' => $label,
            ])->values(),
            'task_priorities' => collect(Task::PRIORITIES)->map(fn ($label, $value) => [
                'value' => $value,
                'label' => $label,
            ])->values(),
            'project_statuses' => [
                ['value' => 'planning', 'label' => 'Planning'],
                ['value' => 'in_progress', 'label' => 'In Progress'],
                ['value' => 'on_hold', 'label' => 'On Hold'],
                ['value' => 'completed', 'label' => 'Completed'],
                ['value' => 'cancelled', 'label' => 'Cancelled'],
            ],
            'invoice_statuses' => [
                ['value' => 'draft', 'label' => 'Draft'],
                ['value' => 'sent', 'label' => 'Sent'],
                ['value' => 'partial', 'label' => 'Partial'],
                ['value' => 'paid', 'label' => 'Paid'],
                ['value' => 'overdue', 'label' => 'Overdue'],
                ['value' => 'cancelled', 'label' => 'Cancelled'],
            ],
            'expense_statuses' => [
                ['value' => 'pending', 'label' => 'Pending'],
                ['value' => 'approved', 'label' => 'Approved'],
                ['value' => 'rejected', 'label' => 'Rejected'],
            ],
            'content_post_types' => collect(ContentPost::POST_TYPES)->map(fn ($label, $value) => [
                'value' => $value,
                'label' => $label,
            ])->values(),
            'content_statuses' => collect(ContentPost::STATUSES)->map(fn ($label, $value) => [
                'value' => $value,
                'label' => $label,
            ])->values(),
            'payment_methods' => ['Cash', 'Bank Transfer', 'UPI', 'Credit Card', 'Debit Card', 'Cheque', 'PayPal', 'Other'],
        ];
    }
}