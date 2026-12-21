<?php

namespace Database\Factories;

use App\Models\Document;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $filename = $this->faker->slug(2).'.pdf';

        return [
            'uuid' => (string) Str::uuid(),
            'disk' => 'local',
            'path' => 'documents/'.$filename,
            'original_name' => $filename,
            'mime_type' => 'application/pdf',
            'size' => $this->faker->numberBetween(1024, 524288),
            'visibility' => 'private',
            'collection' => 'documents',
        ];
    }

    public function publicDisk(): static
    {
        return $this->state(fn () => [
            'disk' => 'public',
            'visibility' => 'public',
        ]);
    }
}
