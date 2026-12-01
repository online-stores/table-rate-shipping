<?php

namespace Lunar\Shipping\Resolvers;

use Illuminate\Support\Collection;
use Lunar\Core\Facades\Converter;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Country;
use Lunar\Core\Models\CustomerGroup;
use Lunar\Core\Models\State;
use Lunar\Shipping\DataTransferObjects\PostcodeLookup;
use Lunar\Shipping\Facades\Shipping;

class ShippingRateResolver
{
    /**
     * The cart to use when resolving.
     */
    protected Cart $cart;

    /**
     * The country to use when resolving.
     */
    protected ?Country $country = null;

    /**
     * The customer group to limit to.
     */
    public ?Collection $customerGroups = null;

    /**
     * The state to use when resolving.
     */
    protected ?string $state = null;

    /**
     * The postcode to use when resolving.
     */
    protected ?string $postcode = null;

    /**
     * The city to use when resolving.
     */
    protected ?string $city = null;

    /**
     * Whether all cart items are in stock.
     */
    protected ?bool $allCartItemsAreInStock = null;

    /**
     * Total cart weight normalised to kg (the Converter's base weight unit).
     */
    protected float $cartWeightKg = 0.0;

    /**
     * Initialise the resolver.
     */
    public function __construct(?Cart $cart = null)
    {
        $this->cart($cart);
    }

    /**
     * Set the cart.
     */
    public function cart(Cart $cart): self
    {
        $this->cart = $cart;

        $shippingMeta = $cart->shippingEstimateMeta;

        $deliveryLines = $this->cart->deliveryLines();

        $this->allCartItemsAreInStock = ! $deliveryLines->first(function ($line) {
            return $line->purchasable->shippable && ! $line->purchasable->canBeFulfilledAtQuantity($line->quantity);
        });

        // Sum all line weights converted to kg so we can cheaply convert to any
        // method's weight_unit later without iterating cart lines again.
        $this->cartWeightKg = (float) $deliveryLines->sum(function ($line) {
            $value = (float) ($line->purchasable->weight_value ?? 0);
            $unit = $line->purchasable->weight_unit ?? 'kg';

            return (float) Converter::from("weight.{$unit}")
                ->to('weight.kg')
                ->value($value * $line->quantity)
                ->convert()
                ->getValue();
        });

        $this->customerGroups = collect([CustomerGroup::getDefault()]);

        if ($user = $this->cart->user) {
            $this->customerGroups = $user->customers->first()?->customerGroups ?: $this->customerGroups;
        }

        if (! empty($shippingMeta)) {
            $this->postcode(
                $shippingMeta['postcode'] ?? null
            );
            $this->country(
                $shippingMeta['country'] ?? null
            );
            $this->state(
                $shippingMeta['state'] ?? null
            );
            $this->city(
                $shippingMeta['city'] ?? null
            );

            return $this;
        }

        if ($shippingAddress = $this->cart->shippingAddress) {
            $this->country(
                $shippingAddress->country
            );
            $this->postcode(
                $shippingAddress->postcode
            );
            $this->state(
                $shippingAddress->state
            );
            $this->city(
                $shippingAddress->city
            );
        }

        return $this;
    }

    /**
     * Set the value for country.
     */
    public function country(?Country $country = null): self
    {
        $this->country = $country;

        return $this;
    }

    public function state($state): self
    {
        $this->state = $state;

        return $this;
    }

    /**
     * Set the value for the city.
     */
    public function city(?string $city): self
    {
        $this->city = $city;

        return $this;
    }

    /**
     * Set the value for the postcode.
     */
    public function postcode(?string $postcode): self
    {
        $this->postcode = $postcode;

        return $this;
    }

    /**
     * Return the cart weight expressed in the given unit.
     */
    protected function cartWeightIn(string $unit): float
    {
        if ($unit === 'kg') {
            return $this->cartWeightKg;
        }

        return (float) Converter::from('weight.kg')
            ->to("weight.{$unit}")
            ->value($this->cartWeightKg)
            ->convert()
            ->getValue();
    }

    /**
     * Return the shipping methods applicable to the cart, from the most
     * specific zones covering the address that offer the cart anything: a
     * city zone's rates replace its state's, and a state zone's replace its
     * country's. A rate counts only if its driver gives the cart an option.
     */
    public function get(): Collection
    {
        if (! $this->country) {
            return collect();
        }

        // Countries without postcodes (Honduras, for Neos) still match their country and state zones.
        $state = $this->state
            ? State::where('country_id', $this->country->id)->whereName($this->state)->first()
            : null;

        $zoneResolver = Shipping::zones()->country(
            $this->country
        )->state(
            $state
        );

        if ($this->city) {
            $zoneResolver->city($this->city, $state);
        }

        if ($this->postcode) {
            $zoneResolver->postcode(
                new PostcodeLookup(
                    country: $this->country,
                    postcode: $this->postcode
                )
            );
        }

        $zones = $zoneResolver->get();

        $shippingRatesBySpecificity = collect();

        foreach ($zones as $zone) {
            $zoneShippingRates = $zone->rates
                ->reject(function ($state) {
                    return ! $state->enabled;
                })
                ->reject(function ($rate) {
                    $method = $rate->shippingMethod()->customerGroup($this->customerGroups)->first();

                    return ! $method;
                })
                ->reject(function ($rate) {
                    $method = $rate->shippingMethod;

                    if (! $method) {
                        return true;
                    }

                    return ! $method->isAvailable(now(config('lunar.shipping-tables.timezone') ?: config('app.timezone')));
                })
                ->reject(function ($rate) {
                    if ($this->allCartItemsAreInStock || ! ($rate->shippingMethod->stock_available ?? false)) {
                        return false;
                    }

                    return true;
                })
                ->reject(function ($rate) {
                    $method = $rate->shippingMethod;
                    $minWeight = $method->min_weight;
                    $maxWeight = $method->max_weight;

                    if ($minWeight === null && $maxWeight === null) {
                        return false;
                    }

                    $cartWeight = $this->cartWeightIn($method->weight_unit ?? 'kg');

                    if ($minWeight !== null && $cartWeight < (float) $minWeight) {
                        return true;
                    }

                    if ($maxWeight !== null && $cartWeight > (float) $maxWeight) {
                        return true;
                    }

                    return false;
                });

            $specificity = $this->specificity($zone->type);

            $shippingRatesBySpecificity->put(
                $specificity,
                $shippingRatesBySpecificity->get($specificity, collect())->merge(
                    $zoneShippingRates->filter(fn ($rate) => $rate->getShippingOption($this->cart) !== null)
                )
            );
        }

        $shippingRates = $shippingRatesBySpecificity
            ->filter(fn (Collection $rates) => $rates->isNotEmpty())
            ->sortKeysDesc()
            ->first() ?? collect();

        return $shippingRates->unique(function ($rate) {
            return $rate->shippingMethod->code;
        });
    }

    /**
     * How narrowly a zone type covers an address.
     */
    protected function specificity(string $zoneType): int
    {
        return match ($zoneType) {
            'cities', 'postcodes' => 3,
            'states' => 2,
            'countries' => 1,
            default => 0,
        };
    }
}
