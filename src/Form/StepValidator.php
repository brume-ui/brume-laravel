<?php

namespace Brume\Form;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** Validates one step of a step form: the full form is checked, and only that step's errors are kept. */
final class StepValidator
{
    /** @throws ValidationException holding only the step's errors */
    public static function validate(Form $form, array $values, string $step, ?Model $record): void
    {
        if (! $form->hasSteps() || ! in_array($step, $form->stepKeys(), true) || ! $form->stepVisible($step, $values)) {
            throw ValidationException::withMessages(['step' => __('brume::form.step_not_found')]);
        }
        try {
            FormValidator::validate($form, $values, $record);
        } catch (ValidationException $e) {
            $paths = $form->stepFields($step);
            $errors = array_filter($e->errors(), function (string $key) use ($paths) {
                foreach ($paths as $path) {
                    if ($key === $path || str_starts_with($key, $path.'.')) {
                        return true;
                    }
                }

                return false;
            }, ARRAY_FILTER_USE_KEY);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }
    }
}
