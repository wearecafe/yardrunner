<?php

namespace Tests\Feature\Yardrunner;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Messages name fields the way the forms do, never by their input names. */
class FieldNamesTest extends TestCase
{
    public function test_every_nested_field_has_a_plain_name(): void
    {
        $names = __('validation.attributes');
        $missing = [];

        foreach (File::allFiles(app_path()) as $file) {
            preg_match_all("/'([a-z_0-9]+(?:\.[a-z_0-9*]+)+)' => \[\s*'(?:required|nullable|sometimes|present|bail|string|integer|numeric|boolean|array|distinct|exclude)/", $file->getContents(), $found);

            foreach ($found[1] as $field) {
                if (! isset($names[$field])) {
                    $missing[] = "{$field} ({$file->getRelativePathname()})";
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'Name these in lang/en/validation.php.');
    }

    public function test_messages_use_the_plain_name(): void
    {
        $errors = Validator::make(
            ['lines' => [['quantity' => '']]],
            ['delivery_address.line1' => ['required'], 'lines.*.quantity' => ['required']],
        )->errors();

        $this->assertSame('The street field is required.', $errors->first('delivery_address.line1'));
        $this->assertSame('The quantity field is required.', $errors->first('lines.0.quantity'));
    }
}
