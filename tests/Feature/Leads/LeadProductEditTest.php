<?php

use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\Product\Models\Product;

/**
 * A Lead that already has products could not be saved from the edit screen:
 * the product-name lookup mounted empty, so its hidden input posted
 * `products[<id>][name]` blank while `product_id` still had a value, and
 * `required_with:products.*.product_id` rejected the request. It looked like
 * a permissions problem because a salesperson hit it first, but it applied to
 * every role. Runs against the real dev database like the rest of the suite.
 */
function createLeadWithProduct(): array
{
    $product = Product::create([
        'name' => 'Producto de prueba '.uniqid(),
        'sku' => 'TEST-'.uniqid(),
        'price' => 1000,
        'quantity' => 1,
    ]);

    $pipeline = app(PipelineRepository::class)->getDefaultPipeline();

    $lead = app(LeadRepository::class)->create([
        'title' => 'Lead con producto '.uniqid(),
        'lead_value' => 1000,
        'status' => 1,
        'user_id' => getDefaultAdmin()->id,
        'lead_pipeline_id' => $pipeline->id,
        'lead_pipeline_stage_id' => $pipeline->stages->first()->id,
        'lead_type_id' => app(TypeRepository::class)->first()->id,
        'entity_type' => 'leads',
        'products' => [
            'product_0' => [
                'product_id' => $product->id,
                'name' => $product->name,
                'price' => 1000,
                'quantity' => 1,
                'amount' => 1000,
            ],
        ],
    ]);

    return [$lead, $product];
}

function deleteLeadFixture(Lead $lead, Product $product): void
{
    $lead->products()->delete();
    $lead->delete();
    $product->delete();
}

it('seeds the product lookup with the product the lead already has', function () {
    [$lead, $product] = createLeadWithProduct();

    try {
        expect($lead->products)->toHaveCount(1);

        $response = test()->actingAs(getDefaultAdmin())
            ->get(route('admin.leads.edit', $lead->id))
            ->assertOk();

        /**
         * The binding that was missing. Without it the lookup renders with no
         * selection and its hidden input posts nothing.
         */
        $response->assertSee('product.product_id ? { id: product.product_id, name: product.name }', false);

        // And the product itself has to reach the page for that binding to
        // have anything to read.
        $response->assertSee($product->name, false);
    } finally {
        deleteLeadFixture($lead, $product);
    }
});

/**
 * The messages `LeadForm` refers to were never defined in the language files,
 * so a failed save showed the raw key on screen.
 */
it('has a real message for every product validation rule', function () {
    foreach ([
        'product-name-required',
        'product-price-required',
        'product-quantity-required',
        'selected-product-not-exist',
    ] as $key) {
        $message = trans('admin::app.leads.'.$key);

        expect($message)->not->toBe('admin::app.leads.'.$key);
        expect($message)->not->toBeEmpty();
    }
});
