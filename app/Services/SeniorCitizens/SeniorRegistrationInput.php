<?php

namespace App\Services\SeniorCitizens;

use App\Enums\NameSuffix;
use App\Models\IdType;
use App\Models\SeniorCitizen;
use App\Services\Sms\SmsText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Validator as InputValidator;

class SeniorRegistrationInput
{
    public const UPPERCASE_FIELDS = ['first_name', 'middle_name', 'last_name', 'address', 'representative_name', 'representative_relationship'];

    public const IDENTITY_DOCUMENT_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp'];

    public const IDENTITY_DOCUMENT_TYPE_ERROR = 'Unsupported file type. Choose another file.';

    public static function nameRules(): array
    {
        $letters = 'regex:/\A[\p{L}\p{M} ]+\z/u';

        return [
            'first_name' => ['required', 'string', 'max:100', $letters],
            'middle_name' => ['nullable', 'string', 'max:100', $letters],
            'last_name' => ['required', 'string', 'max:100', $letters],
            'name_suffix' => ['nullable', 'string', Rule::enum(NameSuffix::class)],
        ];
    }

    public static function requirementsRules(array $input): array
    {
        $checked = ($input['requirements_status'] ?? null) === 'CHECKED';
        $representative = ($input['applicant_type'] ?? 'SELF') === 'REPRESENTATIVE' || filled($input['representative_name'] ?? null) || filled($input['representative_contact'] ?? null);

        return [
            'requirements_status' => ['required', Rule::in(['CHECKED', 'REVIEW'])],
            'requirements_checks' => ['required', 'array:identity,residency,authorization'],
            'requirements_checks.identity' => [$checked ? 'accepted' : 'boolean', 'required'],
            'requirements_checks.residency' => [$checked ? 'accepted' : 'boolean', 'required'],
            'requirements_checks.authorization' => [$checked && $representative ? 'accepted' : 'boolean', 'required'],
            'review_reason' => ['exclude_unless:requirements_status,REVIEW', 'required', 'string', 'min:5', 'max:500'],
        ];
    }

    public static function normalize(array $input): array
    {
        if (array_key_exists('name_suffix', $input)) {
            $input['name_suffix'] = NameSuffix::normalize($input['name_suffix']);
        }

        foreach (self::UPPERCASE_FIELDS as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = mb_strtoupper(trim($input[$field]), 'UTF-8');
            }
        }

        foreach (['contact_number', 'representative_contact'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $local = preg_replace('/[\s()-]/', '', $input[$field]);
                $number = preg_match('/^9[0-9]{9}\z/', $local) ? '+63'.$local : SmsText::mobile($input[$field]);
                if ($number !== null) {
                    $input[$field] = $number;
                }
            }
        }

        return $input;
    }

    public static function representativeRules(array $input, ?SeniorCitizen $senior = null, bool $requireAuthorizationFile = true): array
    {
        $representative = ($input['applicant_type'] ?? 'SELF') === 'REPRESENTATIVE' || filled($input['representative_contact'] ?? null) || filled($input['representative_name'] ?? null);
        $existing = $senior ? self::normalize($senior->only(['representative_name', 'representative_relationship', 'representative_contact'])) : [];
        $changed = ! $senior || collect(['representative_name', 'representative_relationship', 'representative_contact'])->contains(fn ($field) => ($input[$field] ?? null) !== ($existing[$field] ?? null));
        $proofRequired = $requireAuthorizationFile && $representative && ($changed || ! $senior?->documents()->where('document_type', 'AUTHORIZATION')->exists());

        return [
            'contact_number' => ['required', 'string', 'regex:/^\+639\d{9}$/'],
            'applicant_type' => ['sometimes', 'required', Rule::in(['SELF', 'REPRESENTATIVE'])],
            'representative_name' => [Rule::requiredIf($representative), 'nullable', 'string', 'max:180'],
            'representative_relationship' => [Rule::requiredIf($representative), 'nullable', 'string', 'max:100'],
            'representative_contact' => [Rule::requiredIf($representative), 'nullable', 'string', 'regex:/^\+639\d{9}$/'],
            'authorization_file' => [Rule::requiredIf($proofRequired), 'nullable', File::types(['pdf', 'jpg', 'jpeg', 'png'])->max(5120)],
        ];
    }

    public static function birthDateRules(): array
    {
        return ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.today()->subYears(60)->toDateString()];
    }

    public static function rules(array $input, bool $requireAuthorizationFile = true, bool $requireIdentityDocuments = false): array
    {
        $extensions = implode(',', self::IDENTITY_DOCUMENT_EXTENSIONS);
        $identityDocumentRules = ['bail', 'required', 'file', 'extensions:'.$extensions, 'mimes:'.$extensions, 'max:10240'];

        return [
            ...self::requirementsRules($input),
            'barangay_id' => ['required', 'integer', Rule::exists('barangays', 'id')->where('is_active', true)],
            ...self::nameRules(),
            'birth_date' => self::birthDateRules(),
            'sex' => ['required', 'string', 'in:MALE,FEMALE'], 'civil_status' => ['nullable', 'string', 'in:SINGLE,MARRIED,WIDOWED'],
            'address' => ['required', 'string', 'max:1000'],
            'osca_id_number' => ['missing'],
            'photo' => ['prohibited'],
            'identification_file' => $requireIdentityDocuments ? $identityDocumentRules : ['nullable', File::types(['pdf', 'jpg', 'jpeg', 'png'])->max(5120)],
            ...($requireIdentityDocuments ? [
                'birth_certificate_file' => $identityDocumentRules,
                'id_type_id' => ['bail', 'required', 'integer', Rule::exists('id_types', 'id')->where('is_active', true)->whereNot('code', IdType::NO_VALID_ID)],
            ] : []),
            ...self::representativeRules($input, requireAuthorizationFile: $requireAuthorizationFile),
        ];
    }

    public static function checkDuplicate(InputValidator $validator, array $input, ?SeniorCitizen $senior = null): void
    {
        if ($validator->errors()->hasAny(['first_name', 'middle_name', 'last_name', 'name_suffix', 'birth_date'])) {
            return;
        }
        $duplicate = self::identityQuery($input)
            ->when($senior, fn ($query) => $query->whereKeyNot($senior->id))->exists();
        if ($duplicate) {
            $validator->errors()->add('first_name', 'A senior citizen with this name and birth date already exists.');
        }
    }

    public static function identityQuery(array $input): Builder
    {
        return SeniorCitizen::query()->where('birth_date', $input['birth_date'])
            ->whereRaw('lower(first_name) = ?', [mb_strtolower($input['first_name'])])
            ->whereRaw("lower(coalesce(middle_name, '')) = ?", [mb_strtolower(trim($input['middle_name'] ?? ''))])
            ->whereRaw("lower(coalesce(name_suffix, '')) = ?", [mb_strtolower(trim($input['name_suffix'] ?? ''))])
            ->whereRaw('lower(last_name) = ?', [mb_strtolower($input['last_name'])]);
    }

    public static function validator(array $input, ?array $fields = null, bool $requireAuthorizationFile = true, bool $requireIdentityDocuments = false): InputValidator
    {
        $rules = self::rules($input, $requireAuthorizationFile, $requireIdentityDocuments);
        if ($fields !== null) {
            $rules = array_intersect_key($rules, array_flip($fields));
        }
        $messages = self::messages();
        if ($requireIdentityDocuments) {
            foreach (['birth_certificate_file', 'identification_file'] as $field) {
                $messages[$field.'.extensions'] = $messages[$field.'.mimes'] = self::IDENTITY_DOCUMENT_TYPE_ERROR;
            }
        }
        $validator = Validator::make($input, $rules, $messages);
        if ($fields === null || in_array('first_name', $fields)) {
            $validator->after(fn ($validator) => self::checkDuplicate($validator, $input));
        }

        return $validator;
    }

    public static function messages(): array
    {
        return [
            'first_name.regex' => 'First name may contain only letters and spaces.',
            'middle_name.regex' => 'Middle name may contain only letters and spaces.',
            'last_name.regex' => 'Last name may contain only letters and spaces.',
            'name_suffix.enum' => 'Select Jr., Sr., II, III, IV, or V for the name suffix.',
            'requirements_checks.*.accepted' => 'Please check all required document requirements before continuing.',
            'requirements_checks.*.required' => 'Please check all required document requirements before continuing.',
            'id_type_id.required' => 'Select the government-issued ID type.',
            'id_type_id.exists' => 'Select an active government-issued ID type. A valid ID is required to continue.',
            'birth_certificate_file.required' => 'Upload the birth certificate or proof of age.',
            'identification_file.required' => 'Upload the government-issued ID.',
            'photo.max' => 'The photo field must not be greater than 2MB.',
            'birth_date.after_or_equal' => 'Enter the full birth year as shown on the proof of age.',
            'birth_date.before_or_equal' => 'The applicant must be at least 60 years old on the application date.',
            'contact_number.regex' => 'Enter a valid Philippine mobile number: 10 digits starting with 9 after +63.',
            'representative_contact.regex' => 'Enter a valid representative mobile number: 10 digits starting with 9 after +63.',
        ];
    }
}
