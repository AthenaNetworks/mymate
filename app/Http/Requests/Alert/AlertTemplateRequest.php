<?php

namespace App\Http\Requests\Alert;

use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\TemplateContent;
use App\Actions\Alerts\Messages\TemplateRenderer;
use App\Models\AlertTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create or update a message template. Liquid syntax errors block saving (with the field they
 * are in); unknown variables don't, since a template may be written ahead of what it is used for.
 * The editor shows those as warnings from the preview.
 */
class AlertTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var AlertTemplate|null $template */
        $template = $this->route('alert_template');
        $partial = $template !== null ? 'sometimes' : 'required';
        $rules = [
            'name' => [$partial, 'required', 'string', 'max:100', Rule::unique('alert_templates', 'name')->ignore($template?->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'content' => [$partial, 'required', 'array:versions'],
            'content.versions' => ['required_with:content', 'array:'.implode(',', TemplateContent::versionKeys())],
            'content.versions.general' => ['required_with:content', 'array'],
        ];
        foreach (TemplateContent::versionKeys() as $key) {
            $rules["content.versions.{$key}"] ??= ['sometimes', 'array:alert,recovery'];
            foreach (['alert', 'recovery'] as $which) {
                $rules["content.versions.{$key}.{$which}"] = ['sometimes', 'array:subject,body,short'];
                $rules["content.versions.{$key}.{$which}.subject"] = ['sometimes', 'nullable', 'string', 'max:'.TemplateContent::SUBJECT_MAX];
                $rules["content.versions.{$key}.{$which}.body"] = ['sometimes', 'nullable', 'string', 'max:'.TemplateContent::BODY_MAX];
                $rules["content.versions.{$key}.{$which}.short"] = ['sometimes', 'nullable', 'string', 'max:'.TemplateContent::SHORT_MAX];
            }
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! is_array($this->input('content'))) {
                return;
            }
            $contexts = app(AlertContext::class);
            $check = app(TemplateRenderer::class)->check(
                $this->input('content'),
                fn ($condition, $recovery) => $contexts->sample($condition, $recovery),
            );
            foreach ($check['errors'] as $path => $message) {
                $validator->errors()->add("content.{$path}", $message);
            }
        }];
    }

    /** @return array<string, mixed> */
    public function templateAttributes(): array
    {
        $data = $this->validated();
        if (isset($data['content'])) {
            $data['content'] = TemplateContent::normalise($data['content']);
        }

        return $data;
    }
}
