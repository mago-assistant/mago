<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Marketing\CouponManager;

use Magento\Catalog\Api\CategoryListInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Psr\Log\LoggerInterface;

/**
 * Reads the categories and product attributes a cart rule condition points at the way Magento's own cart
 * price rule form does: allowed by Magento_SalesRule::quote, which coupon_manager requires, instead of the
 * catalog resources the REST routes for them demand. The form's category chooser
 * (Magento\SalesRule\Controller\Adminhtml\Promo\Widget\CategoriesJson) and its attribute list need nothing more,
 * so a role that may build a category rule in the admin may build it through Mago too.
 *
 * It runs the same service methods as the routes and returns what REST would have answered, so the caller
 * cannot tell the difference. Only these read-only lookups go around the route ACL; every write still
 * goes through the web API routes.
 */
class CartRuleCatalogReader
{
    private const ATTRIBUTE_ENDPOINT = 'products/attributes/';

    public function __construct(
        private readonly CategoryListInterface $categoryList,
        private readonly ProductAttributeRepositoryInterface $attributeRepository,
        private readonly ServiceInputProcessor $serviceInputProcessor,
        private readonly ServiceOutputProcessor $serviceOutputProcessor,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param string $endpoint "categories/list", "products/attributes" or "products/attributes/{code}"
     * @param array<string, mixed> $params Query parameters, as for the REST route
     * @return array<string, mixed> The REST answer, or ['error' => message]
     */
    public function get(string $endpoint, array $params): array
    {
        try {
            return match (true) {
                $endpoint === 'categories/list' => $this->rest(
                    $this->categoryList->getList($this->searchCriteria(CategoryListInterface::class, $params)),
                    CategoryListInterface::class,
                    'getList'
                ),
                $endpoint === 'products/attributes' => $this->rest(
                    $this->attributeRepository->getList(
                        $this->searchCriteria(ProductAttributeRepositoryInterface::class, $params)
                    ),
                    ProductAttributeRepositoryInterface::class,
                    'getList'
                ),
                str_starts_with($endpoint, self::ATTRIBUTE_ENDPOINT) => $this->rest(
                    $this->attributeRepository->get(
                        rawurldecode(substr($endpoint, strlen(self::ATTRIBUTE_ENDPOINT)))
                    ),
                    ProductAttributeRepositoryInterface::class,
                    'get'
                ),
            };
        } catch (LocalizedException $exception) {
            return ['error' => $exception->getMessage()];
        } catch (\Throwable $throwable) {
            $this->logger->error('Mago could not read the cart rule catalog', ['exception' => $throwable]);

            return ['error' => (string)__('An unexpected error occurred. See the Magento exception log.')];
        }
    }

    /**
     * The search criteria REST builds from the same query parameters
     *
     * @param class-string $serviceClass
     * @param array<string, mixed> $params
     */
    private function searchCriteria(string $serviceClass, array $params): SearchCriteriaInterface
    {
        // The query arrives flat ("searchCriteria[pageSize]"), as on a URL; REST nests it the same way
        parse_str(http_build_query($params), $nested);

        return $this->serviceInputProcessor->process($serviceClass, 'getList', $nested)[0];
    }

    /**
     * @param class-string $serviceClass
     * @return array<string, mixed>
     */
    private function rest(mixed $output, string $serviceClass, string $method): array
    {
        return (array)$this->serviceOutputProcessor->process($output, $serviceClass, $method);
    }
}
