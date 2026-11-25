<?php

namespace Database\Factories;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_name' => fake()->firstName(),
            'client_subtitle' => 'Panitia Acara '.fake()->company(),
            'client_whatsapp' => '+62 8'.fake()->numerify('## #### ####'),
            'event_name' => fake()->company().' Gathering',
            'event_date' => fake()->dateTimeBetween('now', '+3 months'),
            'event_starts_at' => '11:00',
            'event_ends_at' => '14:00',
            'venue' => fake()->streetName(),
            'discount_percent' => 0,
        ];
    }

    /**
     * Bill the given services, e.g. ['3 Hours Unlimited Photobooth' => 3000000].
     *
     * @param  array<string, int>  $lines
     */
    public function withLines(array $lines = ['3 Hours Unlimited Photobooth' => 3000000]): static
    {
        return $this->afterCreating(function (Invoice $invoice) use ($lines): void {
            $position = 0;

            foreach ($lines as $description => $amount) {
                $invoice->lines()->create(['position' => $position++, 'description' => $description, 'amount' => $amount]);
            }
        });
    }
}
