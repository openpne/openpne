<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Requests\DirectMessage\ComposeDirectMessageRequest;
use App\Http\Requests\Member\RequestEmailChangeRequest;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ValidationFieldNameTest extends TestCase
{
    /** @return array<string, array{class-string, string, string}> */
    public static function fields(): array
    {
        return [
            'message subject' => [ComposeDirectMessageRequest::class, 'subject', '件名は必須項目です。'],
            'new email address' => [RequestEmailChangeRequest::class, 'new_email', '新しいメールアドレスは必須項目です。'],
        ];
    }

    #[DataProvider('fields')]
    public function test_an_empty_field_is_named_as_the_form_names_it(string $request, string $field, string $message): void
    {
        $this->app->setLocale('ja');
        $form = new $request;

        $errors = Validator::make([], [$field => $form->rules()[$field]], [], $form->attributes())->errors();

        $this->assertSame($message, $errors->first($field));
    }
}
