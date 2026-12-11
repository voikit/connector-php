<?php

namespace Voikit\Contracts;

/**
 * What a shop's software does for Voikit; queues, retries, full syncs that
 * resume, heartbeats and signatures are the SDK's (Voikit\Sync\Worker).
 *
 * Items are in the protocol's shape (docs/developers/connectors.md, "Sync"):
 *   products  {id, title, description, url, images[], sku, category, price,
 *              salePrice, currency, inStock, attributes{}, variants[], status}
 *   faq       {id, question, answer, alternatives[]}
 *   pages     {id, title, url, content, type}
 * An item whose status is not publish/active (or visible: false) is removed
 * from Voikit, as is an id items() answers null for.
 */
interface ShopAdapter
{
    /** wordpress | digilara | custom: how the Voikit panel shows the connection */
    public function kind();

    /** the shop's public address (https://shop.example) */
    public function siteUrl();

    /** the shop's name, for the connection and its knowledge folder */
    public function name();

    /** {name, version, extensions{}} of the platform (shown in the panel) */
    public function platform();

    /** the base URL of the live questions, on the shop's own host (e.g. https://shop.example/api/voikit) */
    public function endpoint();

    /** the streams this shop sends: some of products, faq, pages */
    public function streams();

    /**
     * Ids of one stream, a page at a time, most useful first (a plan's product
     * limit keeps the first ones). $cursor is null for the first page.
     *
     * @return array{ids: list<string>, next: ?string}
     */
    public function ids($stream, $cursor, $limit);

    /**
     * The items for these ids, keyed by id; an id that is gone (deleted,
     * hidden) maps to null.
     *
     * @param list<string> $ids
     * @return array<string, ?array>
     */
    public function items($stream, array $ids);

    /** The live questions (manifest "operations"); at most 8. */
    public function operations();

    /**
     * Answers one live question: ['ok' => true, 'data' => …, 'text' => '…']
     * or ['ok' => false, 'message' => '…']. $context has phone, phoneSource,
     * channel and language — the customer's phone comes from Voikit, never
     * from the model.
     */
    public function runOperation($key, array $params, array $context);

    /** The event types this shop sends to the account's CRM (order.paid…); empty when none. */
    public function events();

    /** What the shop has, for the panel: ['products' => 420, 'orders' => 1200] */
    public function stats();
}
