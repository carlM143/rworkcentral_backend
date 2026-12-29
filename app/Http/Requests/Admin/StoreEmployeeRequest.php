<?php

namespace App\Http\Requests\Admin;

use App\Models\Company;
use App\Models\Department;
use App\Models\Location;
use App\Models\Position;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // Personal Information
            'employee' => ['required', 'array'],
            'employee.firstname' => ['required', 'string', 'max:100'],
            'employee.lastname' => ['required', 'string', 'max:100'],
            'employee.middlename' => ['nullable', 'string', 'max:100'],
            'employee.suffix' => ['nullable', 'string', 'max:20'],
            'employee.birthday' => ['required', 'date', 'before:today'],
            'employee.gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'employee.civil_status' => ['nullable', Rule::in(['Single', 'Married', 'Widowed', 'Separated', 'Annulled'])],
            'employee.profile_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            // Biometric ID: the user ID enrolled in the biometric device (optional, unique)
            'employee.biometric_no' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('employees', 'biometric_no')],

            // Contact Information
            'contact' => ['required', 'array'],
            'contact.email' => ['required', 'email', 'max:255'],
            'contact.mobile' => ['nullable', 'string', 'max:30'],
            'contact.residential_address' => ['required', 'string', 'max:255'],

            // Employment Information
            'employment' => ['required', 'array'],
            'employment.employment_type_id' => ['required', 'integer', Rule::exists('employment_types', 'id')],
            // Company → its locations and departments → the department's positions
            // (the company is not stored on the employment; it comes from the department)
            'employment.company_id' => ['required', 'integer', Rule::exists('companies', 'id')],
            'employment.department_id' => ['required', 'integer', Rule::exists('departments', 'id')],
            'employment.position_id' => ['required', 'integer', Rule::exists('positions', 'id')],
            'employment.work_schedule_id' => ['nullable', 'integer', Rule::exists('work_schedules', 'id')],
            'employment.location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')],
            'employment.date_hired' => ['required', 'date'],

            // Government Requirements - Optional
            'government_requirements' => ['sometimes', 'array'],
            'government_requirements.*.id_name' => ['required', 'string', 'max:100'],
            'government_requirements.*.id_number' => ['required', 'string', 'max:100'],

            // Salary Setup - Optional
            'salary_setup' => ['sometimes', 'array'],
            'salary_setup.salary_type_id' => ['nullable', 'integer', Rule::exists('salary_types', 'id')],
            'salary_setup.basic_salary' => ['nullable', 'numeric', 'gt:0'],
            'salary_setup.allowance' => ['nullable', 'numeric', 'min:0'],
            'salary_setup.bank_name' => ['nullable', 'string', 'max:255'],
            'salary_setup.account_name' => ['nullable', 'string', 'max:255'],
            'salary_setup.account_number' => ['nullable', 'string', 'max:100'],

            // Emergency Contact - Required
            'contact_persons' => ['required', 'array', 'min:1'],
            'contact_persons.*.name' => ['required', 'string', 'max:255'],
            'contact_persons.*.relationship' => ['required', 'string', 'max:100'],
            'contact_persons.*.contact_number' => ['required', 'string', 'max:30'],
            'contact_persons.*.address' => ['nullable', 'string', 'max:255'],

            // Employment Documents - Optional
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
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $companyId = (int) $this->input('employment.company_id');
                $departmentId = (int) $this->input('employment.department_id');
                $positionId = (int) $this->input('employment.position_id');
                $locationId = $this->input('employment.location_id');

                // Validate active Company
                if (! Company::whereKey($companyId)->where('status', true)->exists()) {
                    $validator->errors()->add(
                        'employment.company_id',
                        'Please select an active company.'
                    );
                }

                // Validate active Department of the selected Company
                if (! Department::whereKey($departmentId)->where('company_id', $companyId)->where('status', true)->exists()) {
                    $validator->errors()->add(
                        'employment.department_id',
                        'Please select an active department of the selected company.'
                    );
                }

                // Validate Location belongs to the selected Company
                if ($locationId !== null && ! Location::whereKey($locationId)->whereHas('companies', fn ($q) => $q->where('companies.id', $companyId))->exists()) {
                    $validator->errors()->add(
                        'employment.location_id',
                        'Please select a location of the selected company.'
                    );
                }

                // Validate Position belongs to selected Department
                if (! Position::whereKey($positionId)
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
