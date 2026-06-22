<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class Lowestdelivery extends Module
{
    public function __construct()
    {
        $this->name = 'lowestdelivery';
        $this->tab = 'front_office_features';
        $this->version = '1.0.0';
        $this->author = 'Kamil Węglicki';
        $this->need_instance = 0;

        parent::__construct();

        $this->displayName = $this->l('Najniższy koszt dostawy');
        $this->description = $this->l('Moduł PrestaShop pokazujący komunikat o dostępnej najniższej dostawie.');
        $this->ps_versions_compliancy = [
            'min' => '8.1.0',
            'max' => _PS_VERSION_,
        ];
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('displayProductAdditionalInfo')
            && $this->registerHook('actionFrontControllerSetMedia');
    }

    public function hookActionFrontControllerSetMedia()
    {
        if ($this->context->controller instanceof ProductController) {
            $this->context->controller->registerStylesheet(
                'module-lowestdelivery-front',
                'modules/' . $this->name . '/views/css/front.css',
                [
                    'media' => 'all',
                    'priority' => 150,
                ]
            );
        }
    }

    public function hookDisplayProductAdditionalInfo($params)
    {
        $productData = $params['product'] ?? null;

        if (empty($productData['id_product'])) {
            return '';
        }

        $idProduct = (int) $productData['id_product'];
        $idProductAttribute = !empty($productData['id_product_attribute'])
            ? (int) $productData['id_product_attribute']
            : (int) Product::getDefaultAttribute((int) $productData['id_product']);

        $product = new Product(
            $idProduct,
            false,
            (int) $this->context->language->id,
            (int) $this->context->shop->id
        );

        if (!Validate::isLoadedObject($product)) {
            return '';
        }

        if (!$this->isProductOrderable($product, $idProductAttribute)) {
            return '';
        }

        if ((bool) $product->is_virtual) {
            return $this->renderDeliveryBox(
                $this->l('This product does not require delivery.'),
                null,
                'info'
            );
        }

        $result = $this->calculateLowestDeliveryCost($product, $idProductAttribute);

        if (!$result['success']) {
            return $this->renderDeliveryBox($result['message'], null, 'warning');
        }

        return $this->renderDeliveryBox(
            $this->l('Lowest delivery cost:'),
            Tools::displayPrice($result['price']),
            'success',
            $result['carrier'] ?? null
        );
    }

    private function renderDeliveryBox(
        string $message,
        ?string $price,
        string $type,
        ?string $carrierName = null
    ): string {
        $this->context->smarty->assign([
            'lowest_delivery_message' => $message,
            'lowest_delivery_price' => $price,
            'lowest_delivery_type' => $type,
            'lowest_delivery_carrier' => $carrierName,
        ]);

        return $this->display(__FILE__, 'views/templates/hook/product.tpl');
    }

    private function calculateLowestDeliveryCost(Product $product, int $idProductAttribute = 0): array
    {
        $cart = null;

        try {
            $cart = new Cart();

            $cart->id_currency = (int) $this->context->currency->id;
            $cart->id_lang = (int) $this->context->language->id;
            $cart->id_shop = (int) $this->context->shop->id;
            $cart->id_shop_group = (int) $this->context->shop->id_shop_group;

            if ($this->context->customer && $this->context->customer->id) {
                $cart->id_customer = (int) $this->context->customer->id;
            }

            $idAddress = $this->resolveDeliveryAddressId();

            if (!$idAddress) {
                return [
                    'success' => false,
                    'price' => null,
                    'message' => $this->l('Delivery cost will be calculated after selecting a delivery address.'),
                ];
            }

            $cart->id_address_delivery = (int) $idAddress;
            $cart->id_address_invoice = (int) $idAddress;

            if (!$cart->add()) {
                return [
                    'success' => false,
                    'price' => null,
                    'message' => $this->l('Unable to create temporary cart for delivery calculation.'),
                ];
            }

            $quantity = $this->resolveMinimalQuantity($product, $idProductAttribute);

            $updateResult = $cart->updateQty(
                $quantity,
                (int) $product->id,
                (int) $idProductAttribute,
                false,
                'up',
                (int) $idAddress,
                null,
                true,
                true
            );

            if (!$updateResult) {
                return [
                    'success' => false,
                    'price' => null,
                    'message' => $this->l('Product could not be added to temporary cart.'),
                ];
            }

            $products = $cart->getProducts();

            if (empty($products)) {
                return [
                    'success' => false,
                    'price' => null,
                    'message' => $this->l('Temporary cart is empty after adding product.'),
                ];
            }

            $deliveryOptions = $cart->getDeliveryOptionList();

            $lowestPrice = null;
            $lowestCarrierName = null;

            foreach ($deliveryOptions as $addressOptions) {
                foreach ($addressOptions as $option) {
                    if (!is_array($option) || !isset($option['total_price_with_tax'])) {
                        continue;
                    }

                    if ($this->shouldSkipDeliveryOption($option)) {
                        continue;
                    }

                    $price = (float) $option['total_price_with_tax'];

                    if ($lowestPrice === null || $price < $lowestPrice) {
                        $lowestPrice = $price;
                        $lowestCarrierName = $this->extractCarrierName($option);
                    }
                }
            }

            if ($lowestPrice === null) {
                return [
                    'success' => false,
                    'price' => null,
                    'message' => $this->l('No available carrier for this product and delivery address.'),
                ];
            }

            return [
                'success' => true,
                'price' => $lowestPrice,
                'carrier' => $lowestCarrierName
            ];
        } catch (Throwable $e) {
            return [
                'success' => false,
                'price' => null,
                'message' => $this->l('Unable to calculate delivery cost at this moment.'),
            ];
        } finally {
            if ($cart instanceof Cart && (int) $cart->id > 0) {
                $cart->delete();
            }
        }
    }

    private function isProductOrderable(Product $product, int $idProductAttribute = 0): bool
    {
        if (!(bool) $product->active) {
            return false;
        }

        if (!(bool) $product->available_for_order) {
            return false;
        }

        $quantity = StockAvailable::getQuantityAvailableByProduct(
            (int) $product->id,
            (int) $idProductAttribute,
            (int) $this->context->shop->id
        );

        if ($quantity > 0) {
            return true;
        }

        return Product::isAvailableWhenOutOfStock((int) $product->out_of_stock);
    }

    private function resolveDeliveryAddressId(): int
    {
        if ($this->context->cart && (int) $this->context->cart->id_address_delivery > 0) {
            return (int) $this->context->cart->id_address_delivery;
        }

        if ($this->context->customer && $this->context->customer->id) {
            $addresses = $this->context->customer->getAddresses((int) $this->context->language->id);

            if (!empty($addresses[0]['id_address'])) {
                return (int) $addresses[0]['id_address'];
            }
        }

        return 0;
    }

    private function resolveMinimalQuantity(Product $product, int $idProductAttribute): int
    {
        if ($idProductAttribute > 0) {
            $combination = new Combination($idProductAttribute);

            if (Validate::isLoadedObject($combination) && (int) $combination->minimal_quantity > 0) {
                return (int) $combination->minimal_quantity;
            }
        }

        return max(1, (int) $product->minimal_quantity);
    }

    private function extractCarrierName(array $option): ?string
    {
        if (empty($option['carrier_list']) || !is_array($option['carrier_list'])) {
            return null;
        }

        foreach ($option['carrier_list'] as $carrierData) {
            if (!empty($carrierData['instance']) && $carrierData['instance'] instanceof Carrier) {
                return $carrierData['instance']->name;
            }

            if (!empty($carrierData['name'])) {
                return $carrierData['name'];
            }
        }

        return null;
    }

    private function shouldSkipDeliveryOption(array $option): bool
    {
        if (empty($option['carrier_list']) || !is_array($option['carrier_list'])) {
            return false;
        }

        $excludedKeywords = [
            'click and collect',
            'collect',
            'pickup',
            'pick up',
            'local pickup',
            'store pickup',
            'in store',

            'odbior',
            'osobisty',
            'w sklepie',
            'punkt odbioru',
        ];

        $normalize = static function ($value): string {
            $value = html_entity_decode(strip_tags((string) $value), ENT_QUOTES, 'UTF-8');

            $value = strtr($value, [
                'ą' => 'a',
                'ć' => 'c',
                'ę' => 'e',
                'ł' => 'l',
                'ń' => 'n',
                'ó' => 'o',
                'ś' => 's',
                'ż' => 'z',
                'ź' => 'z',
                'Ą' => 'A',
                'Ć' => 'C',
                'Ę' => 'E',
                'Ł' => 'L',
                'Ń' => 'N',
                'Ó' => 'O',
                'Ś' => 'S',
                'Ż' => 'Z',
                'Ź' => 'Z',
                '&' => ' and ',
                '-' => ' ',
                '_' => ' ',
            ]);

            if (function_exists('mb_strtolower')) {
                $value = mb_strtolower($value, 'UTF-8');
            } else {
                $value = strtolower($value);
            }

            $value = preg_replace('/[^a-z0-9]+/u', ' ', $value);
            $value = preg_replace('/\s+/', ' ', $value);

            return trim($value);
        };

        $normalizedKeywords = array_map($normalize, $excludedKeywords);

        foreach ($option['carrier_list'] as $carrierData) {
            $textsToCheck = [];

            if (!empty($carrierData['instance']) && $carrierData['instance'] instanceof Carrier) {
                $textsToCheck[] = $carrierData['instance']->name;

                if (!empty($carrierData['instance']->delay)) {
                    if (is_array($carrierData['instance']->delay)) {
                        $idLang = (int) $this->context->language->id;

                        if (!empty($carrierData['instance']->delay[$idLang])) {
                            $textsToCheck[] = $carrierData['instance']->delay[$idLang];
                        }
                    } else {
                        $textsToCheck[] = $carrierData['instance']->delay;
                    }
                }
            }

            if (!empty($carrierData['name'])) {
                $textsToCheck[] = $carrierData['name'];
            }

            if (!empty($carrierData['delay'])) {
                $textsToCheck[] = $carrierData['delay'];
            }

            foreach ($textsToCheck as $text) {
                $normalizedText = $normalize($text);

                foreach ($normalizedKeywords as $keyword) {
                    if ($keyword !== '' && strpos($normalizedText, $keyword) !== false) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}