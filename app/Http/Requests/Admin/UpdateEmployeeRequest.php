<?php

namespace App\Http\Requests\Admin;

use App\Models\Company;
use App\Models\Department;
use App\Models\Location;
use App\Models\Position;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // Personal Information
            'employee' => ['sometimes', 'array'],
            'employee.firstname' => ['sometimes', 'required', 'string', 'max:100'],
            'employee.lastname' => ['sometimes', 'required', 'string', 'max:100'],
            'employee.middlename' => ['nullable', 'string', 'max:100'],
            'employee.suffix' => ['nullable', 'string', 'max:20'],
            'employee.birthday' => ['sometimes', 'required', 'date', 'before:today'],
            'employee.gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'employee.civil_status' => ['nullable', Rule::in(['Single', 'Married', 'Widowed', 'Separated', 'Annulled'])],
            'employee.profile_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            // Biometric ID: unique, except for this employee
            'employee.biometric_no' => [
                'nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique('employees', 'biometric_no')->ignore($this->route('employee')),
            ],

            // Contact Information
            'contact' => ['sometimes', 'array'],
            'contact.email' => ['sometimes', 'required', 'email', 'max:255'],
            'contact.mobile' => ['nullable', 'string', 'max:30'],
            'contact.residential_address' => ['sometimes', 'required', 'string', 'max:255'],

            // Employment Information
            'employment' => ['sometimes', 'array'],
            'employment.employment_type_id' => ['sometimes', 'required', 'integer', Rule::exists('employment_types', 'id')],
            // Company → its locations and departments → the department's positions
            // (the company is not stored on the employment; it comes from the department)
            'employment.company_id' => ['sometimes', 'required', 'integer', Rule::exists('companies', 'id')],
            'employment.department_id' => ['sometimes', 'required', 'integer', Rule::exists('departments', 'id')],
            'employment.position_id' => ['sometimes', 'required', 'integer', Rule::exists('positions', 'id')],
            'employment.work_schedule_id' => ['nullable', 'integer', Rule::exists('work_schedules', 'id')],
            'employment.location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')],
            'employment.date_hired' => ['sometimes', 'required', 'date'],

            // Salary Setup - Optional
            'salary_setup' => ['sometimes', 'array'],
            'salary_setup.salary_type_id' => ['nullable', 'integer', Rule::exists('salary_types', 'id')],
            'salary_setup.basic_salary' => ['nullable', 'numeric', 'gt:0'],
            'salary_setup.allowance' => ['nullable', 'numeric', 'min:0'],
            'salary_setup.bank_name' => ['nullable', 'string', 'max:255'],
            'salary_setup.account_name' => ['nullable', 'string', 'max:255'],
            'salary_setup.account_number' => ['nullable', 'string', 'max:100'],

            // Employee Documents - Optional
            'documents' => ['sometimes', 'array'],
            'documents.*.employment_document_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('employment_documents', 'id'),
            ],
            'documents.*.submitted' => ['sometimes', 'boolean'],
            'documents.*.file' => ['sometimes', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee.biometric_no.unique' => 'This Biometric ID is already assigned to another employee.',
            'employee.biometric_no.regex' => 'Biometric ID can only have letters, numbers, - and _.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty() || ! $this->has('employment')) {
                    return;
                }

                $employee = $this->route('employee');
                $currentEmployment = $employee?->employments()->latest('id')->first();

                $departmentId = (int) $this->input(
                    'employment.department_id',
                    $currentEmployment?->department_id
                );

                $positionId = (int) $this->input(
                    'employment.position_id',
                    $currentEmployment?->position_id
                );

                // Company: the one sent, otherwise the company of the (new or current) department
                $department = Department::find($departmentId);
                $companyId = (int) $this->input('employment.company_id', $department?->company_id);
                $companyChanged = $this->filled('employment.company_id');

                if ($companyChanged && ! Company::whereKey($companyId)->where('status', true)->exists()) {
                    $validator->errors()->add(
                        'employment.company_id',
                        'Please select an active company.'
                    );
                }

                // Validate active department of the selected company
                if (($this->filled('employment.department_id') || $companyChanged)
                    && ! ($department && $department->status && (int) $department->company_id === $companyId)) {
                    $validator->errors()->add(
                        'employment.department_id',
                        'Please select an active department of the selected company.'
                    );
                }

                // Validate location belongs to the selected company
                // (when the company changes, the current location must be replaced too)
                $locationId = $this->exists('employment.location_id')
                    ? $this->input('employment.location_id')
                    : $currentEmployment?->location_id;

                if ($locationId !== null
                    && ($this->exists('employment.location_id') || $companyChanged || $this->filled('employment.department_id'))
                    && ! Location::whereKey($locationId)->whereHas('companies', fn ($q) => $q->where('companies.id', $companyId))->exists()) {
                    $validator->errors()->add(
                        'employment.location_id',
                        'Please select a location of the selected company.'
                    );
                }

                // Validate position belongs to selected department
                if (($this->filled('employment.department_id') || $this->filled('employment.position_id'))
                    && ! Position::whereKey($positionId)
                        ->where('department_id', $departmentId)
                        ->where('status', true)
                        ->exists()) {
                    $validator->errors()->add(
                        'employment.position_id',
                        'Please select an active position belonging to the selected department.'
                    );
                }
            },
        ];
    }
}
