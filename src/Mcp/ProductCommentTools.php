<?php
/**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License 3.0 (AFL-3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to https://devdocs.prestashop.com/ for more information.
 *
 * @author    PrestaShop SA and Contributors <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace PrestaShop\Module\ProductComment\Mcp;

use Context;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\Capability\Attribute\Schema;
use Module;
use PrestaShop\Module\ProductComment\Entity\ProductComment;
use PrestaShop\Module\ProductComment\Repository\ProductCommentRepository;

/**
 * MCP tools to moderate product reviews from an AI agent.
 *
 * The tools are declared with the attributes of the MCP PHP SDK (mcp/sdk), so that any MCP
 * server that reads them can publish them; productcomments::isMcpCompliant() lets the servers
 * find this module. The SDK is not a dependency: attributes are only read through reflection
 * by the server, never by the module.
 *
 * The module supports PHP 7.2, where "#[" starts a comment: every attribute must stay on a
 * single line, and a parameter attribute on its own line, or PHP 7 would comment out the code
 * that follows it.
 */
class ProductCommentTools
{
    const STATUS_PENDING = 'pending';
    const STATUS_APPROVED = 'approved';
    const STATUS_REPORTED = 'reported';

    const MAX_LIMIT = 50;

    /**
     * Lists product reviews to moderate or already published, newest first.
     *
     * @param string $status "pending": waiting for approval, "approved": published, "reported": flagged as abusive by customers
     * @param int $page Page number, starting at 1
     * @param int $limit Number of reviews per page
     *
     * @return array{status: string, page: int, limit: int, total: int, reviews: list<array<string, mixed>>}
     */
    #[McpTool(name: 'productcomments_list_reviews', title: 'Product reviews: list', annotations: new ToolAnnotations(null, true, null, null, false))]
    public function listReviews(
        #[Schema(enum: ['pending', 'approved', 'reported'])]
        string $status = self::STATUS_PENDING,
        #[Schema(minimum: 1)]
        int $page = 1,
        #[Schema(minimum: 1, maximum: 50)]
        int $limit = 20
    ): array {
        if (!in_array($status, [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REPORTED], true)) {
            throw new ProductCommentToolCallException('Unknown status: use "pending", "approved" or "reported".');
        }
        $page = max(1, $page);
        $limit = min(self::MAX_LIMIT, max(1, $limit));

        $context = Context::getContext();
        $langId = (int) $context->language->id;
        $shopId = (int) $context->shop->id;
        $repository = $this->getRepository();

        if (self::STATUS_REPORTED === $status) {
            // Reported reviews are few: the repository returns them all, the page is cut here.
            $rows = $repository->getReportedComments($langId, $shopId);
            $total = count($rows);
            $rows = array_slice($rows, ($page - 1) * $limit, $limit);
        } else {
            $validate = self::STATUS_APPROVED === $status ? 1 : 0;
            $rows = $repository->getByValidate($langId, $shopId, $validate, false, $page, $limit);
            $total = $repository->getCountByValidate($validate);
        }

        return [
            'status' => $status,
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'reviews' => array_map([$this, 'presentReview'], $rows),
        ];
    }

    /**
     * Returns the average grade (out of 5) and the number of published reviews of a product.
     *
     * @param int $productId ID of the product
     *
     * @return array{product_id: int, average_grade: float, reviews_count: int}
     */
    #[McpTool(name: 'productcomments_get_product_rating', title: 'Product reviews: product rating', annotations: new ToolAnnotations(null, true, null, null, false))]
    public function getProductRating(
        #[Schema(minimum: 1)]
        int $productId
    ): array {
        $repository = $this->getRepository();

        return [
            'product_id' => $productId,
            'average_grade' => round($repository->getAverageGrade($productId, true), 2),
            'reviews_count' => $repository->getCommentsNumber($productId, true),
        ];
    }

    /**
     * Approves a pending review: it is published on the product page.
     *
     * @param int $reviewId ID of the review, as returned by productcomments_list_reviews
     *
     * @return array{review_id: int, status: string}
     */
    #[McpTool(name: 'productcomments_approve_review', title: 'Product reviews: approve', annotations: new ToolAnnotations(null, false, false, true, false))]
    public function approveReview(
        #[Schema(minimum: 1)]
        int $reviewId
    ): array {
        $repository = $this->getRepository();
        $review = $this->findReview($repository, $reviewId);

        if (!$review->isValidate()) {
            $repository->validate($review, 1);
            $this->clearCache();
        }

        return ['review_id' => $reviewId, 'status' => self::STATUS_APPROVED];
    }

    /**
     * Deletes a review, with its grades, reports and usefulness votes. This cannot be undone.
     *
     * @param int $reviewId ID of the review, as returned by productcomments_list_reviews
     *
     * @return array{review_id: int, deleted: bool}
     */
    #[McpTool(name: 'productcomments_delete_review', title: 'Product reviews: delete', annotations: new ToolAnnotations(null, false, true, true, false))]
    public function deleteReview(
        #[Schema(minimum: 1)]
        int $reviewId
    ): array {
        $repository = $this->getRepository();
        $repository->delete($this->findReview($repository, $reviewId));
        $this->clearCache();

        return ['review_id' => $reviewId, 'deleted' => true];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentReview(array $row): array
    {
        return [
            'review_id' => (int) $row['id_product_comment'],
            'product_id' => (int) $row['id_product'],
            'product_name' => isset($row['name']) ? (string) $row['name'] : null,
            'author' => isset($row['customer_name']) ? (string) $row['customer_name'] : null,
            'title' => isset($row['title']) ? (string) $row['title'] : null,
            'content' => (string) $row['content'],
            'grade' => (float) $row['grade'],
            'date_add' => (string) $row['date_add'],
        ];
    }

    private function findReview(ProductCommentRepository $repository, int $reviewId): ProductComment
    {
        $review = $repository->find($reviewId);
        if (null === $review || $review->isDeleted()) {
            throw new ProductCommentToolCallException(sprintf('Review %d not found: call productcomments_list_reviews to get the IDs.', $reviewId));
        }

        return $review;
    }

    private function getRepository(): ProductCommentRepository
    {
        $module = Module::getInstanceByName('productcomments');
        if (!$module instanceof \ProductComments || !$module->active) {
            throw new ProductCommentToolCallException('The productcomments module is not enabled on this shop.');
        }

        /** @var ProductCommentRepository $repository */
        $repository = $module->get('product_comment_repository');

        return $repository;
    }

    /**
     * Same cache clearing as the moderation actions of the module configuration page.
     */
    private function clearCache(): void
    {
        $module = Module::getInstanceByName('productcomments');
        if ($module instanceof \ProductComments) {
            $module->clearReviewsCache();
        }
    }
}
