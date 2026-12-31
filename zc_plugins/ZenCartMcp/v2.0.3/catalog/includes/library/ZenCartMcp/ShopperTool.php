<?php
declare(strict_types=1);

namespace ZenCartMcp;

/**
 * A tool the store's chatbot may offer to shoppers.
 *
 * The chatbot reads these options from tools/list. Tools that do not
 * implement this interface are never offered to a shopper.
 */
interface ShopperTool extends Tool
{
    /**
     * Every key is optional.
     *
     * - login (bool): only for a shopper who is logged in to the store.
     * - identity (array<string, string>): arguments the chatbot fills in from
     *   the shopper's login, as argument name => email, customers_id,
     *   first_name or last_name. The assistant neither sees nor sets them.
     *   A tool with identity arguments always needs a login.
     * - changes_order (bool): set false on a mutating tool that does not
     *   change an order. Any other mutating tool is offered only when the
     *   chatbot's order changes setting is on.
     * - replaces (string): mcp_order_lookup, to answer order questions with
     *   this tool instead of the chatbot's own order lookup.
     * - instructions (string): when and how the assistant should use the tool.
     *
     * @return array<string, mixed>
     */
    public function shopperOptions(): array;
}
