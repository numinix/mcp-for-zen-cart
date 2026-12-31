"""zctest browser test (local): MCP for Zen Cart as a store owner and an AI client use it.

Mints and revokes tokens and changes the settings in admin, and calls the
endpoint with every kind of token. Runs after mcp_store_setup.php.
"""
from __future__ import annotations

import hashlib
import hmac
import html
import json
import os
import re
import sys

import requests
from playwright.sync_api import sync_playwright

ADMIN = os.environ["ZCTEST_ADMIN_URL"].rstrip("/") + "/"
BASE = os.environ["ZCTEST_BASE_URL"].rstrip("/") + "/"
ENDPOINT = BASE + "zen_cart_mcp.php"
LEGACY_ENDPOINT = BASE + "numinix_mcp.php"
LEGACY_TOKEN = "numinix_mcp_" + "A" * 26
BASIC = (os.environ["ZCTEST_BASIC_USER"], os.environ.get("ZCTEST_BASIC_PASSWORD", "")) if os.environ.get("ZCTEST_BASIC_USER") else None
failures = 0


def check(ok: bool, label: str, detail: object = "") -> None:
    global failures
    print(("PASS: " if ok else "FAIL: ") + label + (f" -- {ascii(detail)[:500]}" if detail != "" and not ok else ""))
    if not ok:
        failures += 1


def post(token: str | None, body: str, endpoint: str = ENDPOINT, extra_headers: dict | None = None) -> requests.Response:
    # Basic auth, where a store has it, needs the Authorization header itself.
    headers = {"Content-Type": "application/json"} | (extra_headers or {})
    if token:
        headers["X-MCP-Authorization"] = "Bearer " + token
    return requests.post(endpoint, data=body, headers=headers, auth=BASIC, timeout=60, verify=False)


def rpc(token: str | None, method: str, params: dict | None = None, endpoint: str = ENDPOINT, headers: dict | None = None) -> dict:
    answer = post(token, json.dumps({"jsonrpc": "2.0", "id": 1, "method": method, "params": params or {}}), endpoint, headers)
    try:
        return answer.json() | {"http": answer.status_code}
    except ValueError:
        return {"http": answer.status_code, "not_json": answer.text[:400]}


def call(token: str | None, name: str, arguments: dict | None = None, endpoint: str = ENDPOINT, headers: dict | None = None) -> dict:
    return rpc(token, "tools/call", {"name": name, "arguments": arguments or {}}, endpoint, headers)


def shopper_headers(token: str, customers_id: int) -> dict:
    signature = hmac.new(token.encode(), f"customer:{customers_id}".encode(), hashlib.sha256).hexdigest()
    return {"X-MCP-Customer-Identity": f"{customers_id}.{signature}"}


def result(answer: dict) -> dict:
    return answer.get("result", {}).get("structuredContent", {})


def names(answer: dict) -> dict[str, dict]:
    return {tool["name"]: tool for tool in answer.get("result", {}).get("tools", [])}


def refused(answer: dict) -> bool:
    return "error" in answer or answer.get("result", {}).get("isError") is True


requests.packages.urllib3.disable_warnings()

with sync_playwright() as p:
    browser = p.chromium.launch()
    options: dict = {"viewport": {"width": 1360, "height": 1000}, "ignore_https_errors": True}
    if BASIC:
        options["http_credentials"] = {"username": BASIC[0], "password": BASIC[1]}
    page = browser.new_context(**options).new_page()
    page.set_default_timeout(60000)
    page.goto(ADMIN + "index.php?cmd=login")
    page.fill('input[name^="admin_name"]', os.environ["ZCTEST_ADMIN_USER"])
    page.fill('input[name="admin_pass"]', os.environ["ZCTEST_ADMIN_PASSWORD"])
    page.press('input[name="admin_pass"]', "Enter")
    page.wait_for_load_state("load")

    # Install the packaged example extension through Plugin Manager, as the
    # developer guide instructs. Zen Cart itself does not enforce its
    # requiresPlugins entry; the extension's runtime core-status guard does.
    page.goto(ADMIN + "index.php?cmd=plugin_manager&page=1&colKey=ExampleMcpExtension&action=install")
    page.wait_for_load_state("load")
    page.locator('form[name="plugininstall"] button[type="submit"]').click()
    page.wait_for_load_state("load")

    settings_url = ADMIN + "index.php?cmd=zen_cart_mcp_settings"

    def submit(action: str, fields: dict[str, str]) -> None:
        page.goto(settings_url)
        form = page.locator(f'form:has(input[name="zen_cart_mcp_action"][value="{action}"])').first
        for name, value in fields.items():
            field = form.locator(f'[name="{name}"]')
            field.select_option(value) if field.evaluate("e => e.tagName") == "SELECT" else field.fill(value)
        form.locator('button[type="submit"]').click()
        page.wait_for_load_state("load")

    tokens: dict[str, str] = {}
    for scope in ("chatbot", "readonly", "operator", "admin"):
        submit("mint_token", {"scope": scope, "label": "zctest " + scope})
        text = page.locator("body").inner_text()
        found = re.search(r"zen_cart_mcp_[A-Z2-7]{26}", text)
        tokens[scope] = found.group(0) if found else ""
        check(bool(found) and ENDPOINT in text.replace("\\/", "/"), f"admin mints a {scope} token and shows the client setup")
    page.goto(settings_url)
    check(not any(t in page.content() for t in tokens.values() if t), "tokens are shown only once")
    check(all(f"zctest {scope}" in page.content() for scope in tokens), "every token is listed")
    page.goto(settings_url)
    mint_form = page.locator('form:has(input[name="zen_cart_mcp_action"][value="mint_token"])').first
    mint_form.locator('select[name="scope"]').evaluate("e => { const o = document.createElement('option'); o.value = 'bogus'; o.text = 'bogus'; e.appendChild(o); e.value = 'bogus'; }")
    mint_form.locator('button[type="submit"]').click()
    page.wait_for_load_state("load")
    check(any("Invalid token scope." in text for text in page.locator(".alert-danger").all_inner_texts()), "settings rejects an unknown token scope")

    # The copy-paste client snippets are part of the release surface. Each
    # client uses a different remote-transport dialect, so parse the rendered
    # blocks instead of merely checking that the endpoint URL appears.
    submit("mint_token", {"scope": "operator", "label": "zctest snippets"})
    snippet_html = page.content()
    snippet_blocks = [html.unescape(re.sub(r"<[^>]+>", "", block)).strip() for block in re.findall(r"<pre[^>]*>(.*?)</pre>", snippet_html, re.S)]
    check(len(snippet_blocks) >= 6, "settings shows token and client setup snippets", len(snippet_blocks))

    def snippet_json(index: int) -> dict:
        try:
            return json.loads(snippet_blocks[index])
        except (IndexError, json.JSONDecodeError):
            return {}

    def only_server(config: dict) -> dict:
        servers = config.get("mcpServers", {})
        return next(iter(servers.values()), {}) if isinstance(servers, dict) and servers else {}

    cursor_entry = only_server(snippet_json(1))
    claude_entry = only_server(snippet_json(2))
    cline_entry = only_server(snippet_json(3))
    continue_text = snippet_blocks[4] if len(snippet_blocks) > 4 else ""
    check(cursor_entry.get("url") == ENDPOINT and "type" not in cursor_entry and "X-MCP-Authorization" in cursor_entry.get("headers", {}), "Cursor snippet uses its bare-url remote format", cursor_entry)
    check(claude_entry.get("type") == "http" and claude_entry.get("url") == ENDPOINT and "Authorization" in claude_entry.get("headers", {}), "Claude snippet uses type http inside mcpServers", claude_entry)
    check(cline_entry.get("type") == "streamableHttp" and cline_entry.get("url") == ENDPOINT and cline_entry.get("disabled") is False and cline_entry.get("autoApprove") == [], "Cline snippet uses streamableHttp", cline_entry)
    check("type: streamable-http" in continue_text and "requestOptions:" in continue_text and "X-MCP-Authorization:" in continue_text and ENDPOINT in continue_text, "Continue snippet uses streamable-http YAML", continue_text)

    # Make the endpoint checks deterministic. In a cross-key migration run the
    # seed deliberately sets public discovery on to prove the old setting moves;
    # migration_verify checks that evidence before this broader flow starts.
    submit("save_settings", {"enabled": "true", "public_enabled": "false", "dry_run": "false"})
    check(page.locator('select[name="enabled"]').input_value() == "true" and page.locator('select[name="public_enabled"]').input_value() == "false" and page.locator('select[name="dry_run"]').input_value() == "false", "settings redisplays the just-saved database values")

    # The endpoint itself.
    answer = requests.get(ENDPOINT, auth=BASIC, timeout=60, verify=False)
    check(answer.status_code == 405, "GET is refused", answer.status_code)
    answer = post(tokens["operator"], "not json")
    check(answer.status_code == 400, "a body that is not JSON is refused", answer.text)
    for label, token in (("no token", None), ("an unknown token", "zen_cart_mcp_" + "Z" * 26)):
        check(rpc(token, "tools/list")["http"] == 401, f"{label} is refused")
    answer = rpc(tokens["operator"], "initialize")
    check(answer.get("result", {}).get("serverInfo", {}).get("name") == "zen-cart-mcp", "initialize names the server", answer)
    legacy_answer = rpc(tokens["operator"], "initialize", endpoint=LEGACY_ENDPOINT)
    check(legacy_answer.get("result", {}).get("serverInfo", {}).get("name") == "zen-cart-mcp", "the legacy endpoint shim reaches the renamed server", legacy_answer)
    check(rpc(LEGACY_TOKEN, "tools/list", endpoint=LEGACY_ENDPOINT)["http"] == 200, "a migrated Numinix MCP token still verifies", rpc(LEGACY_TOKEN, "tools/list", endpoint=LEGACY_ENDPOINT))
    check(rpc(LEGACY_TOKEN, "tools/list")["http"] == 200, "a migrated Numinix MCP token verifies on the new endpoint")

    # What each kind of token sees.
    listed = {scope: names(rpc(token, "tools/list")) for scope, token in tokens.items()}
    check({"order.get", "order.status.set", "zctest.staff", "zctest.points", "zctest.legacy_override", "zctest.dropin", "example.store_time", "example.order_note.add", "example.shopper_points"} <= set(listed["operator"]), "operator: store and built-in tools are listed", sorted(listed["operator"]))
    check(not any(tool["mutates"] for tool in listed["readonly"].values()) and "order.get" in listed["readonly"], "readonly: only tools that change nothing are listed")
    check("zctest.points" in listed["chatbot"] and "example.shopper_points" in listed["chatbot"] and "store.ping" in listed["chatbot"], "chatbot: tools marked for shoppers are listed", sorted(listed["chatbot"]))
    hidden = {"zctest.staff", "order.get", "order.search", "customer.get", "customer.search", "order.status.set", "order.cancel.request"} & set(listed["chatbot"])
    check(not hidden, "chatbot: staff, order and customer tools are not listed", sorted(hidden))
    check(listed["operator"]["zctest.points"].get("shopper", {}).get("identity") == {"customers_id": "customers_id"} and "shopper" not in listed["operator"]["zctest.staff"], "only the shopper tool carries shopper options")

    # Tools with real answers.
    order = result(call(tokens["operator"], "order.get", {"orders_id": 700001}))
    check(str(order.get("order", {}).get("customers_id")) == "700001" and [p["products_name"] for p in order.get("products", [])] == ["zctest product one"] and len(order.get("totals", [])) == 9, "operator: order.get returns the order", order)
    check(order.get("edit_orders_available") is True, "operator: order.get discovers an extension-registered Edit Orders entry point in the renamed admin directory", order)
    check(result(call(tokens["operator"], "order.get", {"orders_id": 799999})).get("error") == "order_not_found", "operator: an unknown order is not found")
    found_orders = result(call(tokens["operator"], "order.search", {"email": "zctest-mcp-two@example.com"})).get("orders", [])
    check([str(o["orders_id"]) for o in found_orders] == ["700002"], "operator: order.search finds one customer's order", found_orders)
    chatbot_one = shopper_headers(tokens["chatbot"], 700001)
    chatbot_two = shopper_headers(tokens["chatbot"], 700002)
    check(result(call(tokens["chatbot"], "zctest.points", {"customers_id": 700001}, headers=chatbot_one)) == {"points_for": 700001}, "chatbot: the signed shopper tool answers")
    answer = call(tokens["chatbot"], "zctest.points", {"customers_id": 700002}, headers=chatbot_one)
    check(refused(answer), "chatbot: a signed shopper cannot act on another customer", answer)
    check(result(call(tokens["operator"], "zctest.legacy_override")) == {"legacy_override": True}, "operator: a legacy observer override registers its custom tool")
    check(result(call(tokens["operator"], "zctest.dropin")) == {"dropin": True}, "operator: the extra_configures drop-in tool answers")
    check(result(call(tokens["operator"], "example.store_time")).get("ok") is True, "example extension: the read-only tool answers")
    check(result(call(tokens["chatbot"], "example.shopper_points", {"customers_id": 700001}, headers=chatbot_one)).get("customers_id") == 700001, "example extension: the shopper tool answers a signed chatbot token")
    answer = call(tokens["chatbot"], "example.shopper_points", {"customers_id": 700001}, headers=chatbot_two)
    check(refused(answer), "example extension: a mismatched signed shopper is refused", answer)
    enriched_product = result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {})
    check(enriched_product.get("example_inventory_note") == "Example enrichment for product 1", "example extension: product enrichment adds a field", enriched_product)
    check(enriched_product.get("products_name") != "example core-key overwrite attempt", "example extension: product enrichment cannot overwrite a core key", enriched_product)
    for name in ("zctest.staff", "order.get", "customer.get", "order.status.set"):
        answer = call(tokens["chatbot"], name, {"orders_id": 700001, "customers_id": 700001, "orders_status": 2})
        check(answer.get("error", {}).get("message") == "tool_not_found", f"chatbot: {name} is refused", answer)

    # Chatbot actions stay bound to the signed shopper in the chat.
    reset_existing = result(call(tokens["chatbot"], "customer.password.reset", {"email": "zctest-mcp-one@example.com"}, headers=chatbot_one))
    reset_missing = result(call(tokens["operator"], "customer.password.reset", {"email": "nobody@example.com"}))
    check(refused(call(tokens["chatbot"], "customer.password.reset", {"email": "nobody@example.com"}, headers=chatbot_one)), "chatbot: password reset is bound to the signed shopper")
    check(reset_existing.get("message") == reset_missing.get("message") and not reset_existing.get("sent"), "password reset gives one anti-enumeration answer", {"existing": reset_existing, "missing": reset_missing})
    answer = call(tokens["operator"], "zctest.email_archive.find", {"to": "zctest-mcp-one@example.com", "subject_contains": "password", "text_contains": "password"})
    check(result(answer).get("found") is True, "password reset dispatches the store email", result(answer))
    answer = call(tokens["chatbot"], "customer.newsletter.set", {"customers_id": 700002, "subscribed": True}, headers=chatbot_one)
    check(refused(answer), "chatbot: newsletter cannot change another customer", answer)

    verify_empty = call(tokens["chatbot"], "email.verification.verify", {"email": "zctest-mcp-one@example.com", "code": "000000"}, headers=chatbot_one)
    check(refused(verify_empty), "email verification requires a real emailed code", verify_empty)
    sent = result(call(tokens["chatbot"], "email.verification.send", {"email": "zctest-mcp-one@example.com", "name": "Zctest one"}, headers=chatbot_one))
    check(sent.get("sent") is True and "verification_code" not in sent, "verification send does not expose the code", sent)
    archived_code = result(call(tokens["operator"], "zctest.email_archive.find", {"to": "zctest-mcp-one@example.com", "subject_contains": "verification"}))
    code_match = re.search(r"\b\d{6}\b", (archived_code.get("text") or "") + (archived_code.get("html") or ""))
    check(archived_code.get("found") is True and bool(code_match), "verification code is delivered by email", archived_code)
    verified = result(call(tokens["chatbot"], "email.verification.verify", {"email": "zctest-mcp-one@example.com", "code": code_match.group(0) if code_match else "999999"}, headers=chatbot_one))
    check(verified.get("verified") is True, "the emailed verification code verifies", verified)

    # Every listed tool answers a controlled JSON-RPC result when required
    # values are missing; validation happens before PHP reads undefined keys.
    # Use a fresh bucket for the exhaustive sweep because migrated stores can
    # legitimately retain a lower per-token rate limit than the flow needs.
    submit("mint_token", {"scope": "admin", "label": "zctest validation sweep"})
    text = page.locator("body").inner_text()
    found = re.search(r"zen_cart_mcp_[A-Z2-7]{26}", text)
    sweep_token = found.group(0) if found else ""
    missing_argument_answers = []
    for name, tool in sorted(listed["admin"].items()):
        required = tool["inputSchema"].get("required") or []
        if required:
            missing_argument_answers.append(call(sweep_token, name, {}))
    check(len(missing_argument_answers) > 40 and all("result" in answer for answer in missing_argument_answers), "tools with required arguments return controlled validation errors", missing_argument_answers[:3])

    # Changing an order.
    def history() -> list[dict]:
        return result(call(tokens["operator"], "order.get", {"orders_id": 700001})).get("status_history", [])

    check(refused(call(tokens["readonly"], "order.comment.add", {"orders_id": 700001, "comment": "zctest readonly"})), "readonly: a change is refused")
    call(tokens["operator"], "order.comment.add", {"orders_id": 700001, "comment": "zctest preview", "dry_run": True})
    check(len(history()) == 1, "a refused change and a dry run change nothing", history())
    call(tokens["operator"], "order.comment.add", {"orders_id": 700001, "comment": "zctest staff note"})
    added = [h for h in history() if h["comments"] == "zctest staff note"]
    check(len(added) == 1 and str(added[0]["customer_notified"]) == "-1", "operator: a comment is added, hidden from the customer", added)

    # NX-6411 regressions: positive-stored discount rows subtract while fees add,
    # and a preview confirm token binds exactly to the same pricing final state.
    recalculated = result(call(tokens["admin"], "order.totals.recalculate", {"orders_id": 700001})).get("totals", [])
    total_rows = [row for row in recalculated if row.get("class") == "ot_total"]
    check(len(total_rows) == 1 and abs(float(total_rows[0]["value"]) - 12.0) < 0.001, "recalculate subtracts coupon rows, adds fee rows and preserves recorded shipping tax", recalculated)
    tax_rows = [row for row in recalculated if row.get("class") == "ot_tax"]
    check(len(tax_rows) == 1 and abs(float(tax_rows[0]["value"]) - 2.0) < 0.001 and len(recalculated) == 8, "recalculate consolidates duplicate tax rows", recalculated)
    recalculated_again = result(call(tokens["admin"], "order.totals.recalculate", {"orders_id": 700001})).get("totals", [])
    total_rows = [row for row in recalculated_again if row.get("class") == "ot_total"]
    check(len(total_rows) == 1 and abs(float(total_rows[0]["value"]) - 12.0) < 0.001, "recalculate is stable on an already-correct total", recalculated_again)
    preview_args = {"products_id": 1, "price": 10, "special_price": 1}
    preview = result(call(tokens["admin"], "product.preview", preview_args))
    confirm_token = preview.get("confirm_token")
    check(bool(confirm_token), "product.preview mints a token for a large price change", preview)
    wrong = call(tokens["admin"], "product.pricing.update", preview_args | {"special_price": 2, "confirm_token": confirm_token})
    check(refused(wrong) or result(wrong).get("error"), "a pricing token for a different final state is refused", wrong)
    updated = result(call(tokens["admin"], "product.pricing.update", preview_args | {"confirm_token": confirm_token}))
    check(updated.get("ok") is True, "the matching pricing confirmation token is accepted", updated)
    updated_product = result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {})
    check(str(updated_product.get("master_categories_id")) == "2" and float(updated_product.get("products_price_sorter", -1)) >= 0, "product pricing keeps derived fields valid", updated_product)
    invalid_status = call(tokens["admin"], "product.status.set", {"products_id": 1, "status": 7})
    invalid_email = call(tokens["admin"], "customer.email.update", {"customers_id": 700001, "email": "not an email"})
    check(refused(invalid_status) and refused(invalid_email), "product status and customer email inputs are validated", {"status": invalid_status, "email": invalid_email})

    # Order email and status paths validate real records and use Zen Cart mail.
    resent = result(call(tokens["chatbot"], "order.confirmation.resend", {"orders_id": 700001, "customers_id": 700001}, headers=chatbot_one))
    check(resent.get("ok") is True, "order confirmation resend succeeds", resent)
    archived_confirmation = result(call(tokens["operator"], "zctest.email_archive.find", {"to": "zctest-mcp-one@example.com", "subject_contains": "Order", "text_contains": "700001"}))
    check(archived_confirmation.get("found") is True, "order confirmation resend dispatches email", archived_confirmation)
    check(refused(call(tokens["admin"], "order.status.set", {"orders_id": 799999, "orders_status": 2})), "order status rejects a missing order")
    check(refused(call(tokens["admin"], "order.status.set", {"orders_id": 700001, "orders_status": 9999})), "order status rejects a missing status")
    status_result = result(call(tokens["admin"], "order.status.set", {"orders_id": 700001, "orders_status": 2, "comment": "zctest customer notice", "notify_customer": True}))
    check(status_result.get("ok") is True, "order status update succeeds", status_result)
    archived_status = result(call(tokens["operator"], "zctest.email_archive.find", {"to": "zctest-mcp-one@example.com", "subject_contains": "Order", "text_contains": "zctest customer notice"}))
    check(archived_status.get("found") is True, "customer notification sends an order email", archived_status)

    # Temporary-password confirmations are bound to the intended password hash,
    # without echoing the password back in the preview payload.
    missing_temp_preview = call(tokens["admin"], "order.preview", {"action": "customer.password.temp", "payload": {"customers_id": 700001}})
    check(refused(missing_temp_preview), "temporary-password preview requires the intended password", missing_temp_preview)
    temp_password = "zctest-temporary-password"
    temp_preview = result(call(tokens["admin"], "order.preview", {"action": "customer.password.temp", "payload": {"customers_id": 700001, "temp_password": temp_password}}))
    temp_confirm = temp_preview.get("confirm_token")
    check(bool(temp_confirm) and temp_preview.get("payload", {}).get("temp_password_hash") == hashlib.sha256(temp_password.encode()).hexdigest() and "temp_password" not in temp_preview.get("payload", {}), "temporary-password preview mints a normalized confirmation token", temp_preview)
    wrong_temp = call(tokens["admin"], "customer.password.temp", {"customers_id": 700001, "temp_password": "wrong-password", "confirm_token": temp_confirm})
    check(refused(wrong_temp), "temporary-password confirmation rejects a different password", wrong_temp)
    confirmed_temp = result(call(tokens["admin"], "customer.password.temp", {"customers_id": 700001, "temp_password": temp_password, "confirm_token": temp_confirm}))
    check(confirmed_temp.get("ok") is True, "temporary-password confirmation accepts the matching password", confirmed_temp)

    # Order-line changes go through the detected editable-order path and stock
    # is decremented and restored, never applied to another customer's order.
    before_qty = float(result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {}).get("products_quantity", 0))
    negative_add = call(tokens["admin"], "order.line.add", {"orders_id": 700001, "products_id": 1, "quantity": -1, "price": 1})
    negative_update = call(tokens["admin"], "order.line.update", {"orders_products_id": 700001, "quantity": -1})
    after_negative_qty = float(result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {}).get("products_quantity", 0))
    check(refused(negative_add) and refused(negative_update) and after_negative_qty == before_qty, "negative order-line quantities are refused without changing stock", {"add": negative_add, "update": negative_update, "before": before_qty, "after": after_negative_qty})
    too_many = call(tokens["admin"], "order.line.add", {"orders_id": 700001, "products_id": 1, "quantity": int(before_qty) + 1, "price": 1})
    check(refused(too_many), "order.line.add rejects insufficient stock", too_many)
    unchanged_qty = float(result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {}).get("products_quantity", 0))
    check(unchanged_qty == before_qty, "insufficient-stock order line leaves stock unchanged", {"before": before_qty, "after": unchanged_qty})
    added_line = result(call(tokens["admin"], "order.line.add", {"orders_id": 700001, "products_id": 1, "quantity": 1, "price": 1}))
    added_id = int(added_line.get("orders_products_id") or 0)
    check(added_id > 0, "order.line.add finds the Edit Orders path", added_line)
    after_add_qty = float(result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {}).get("products_quantity", 0))
    check(after_add_qty == before_qty - 1, "order.line.add decrements stock", {"before": before_qty, "after": after_add_qty})
    call(tokens["admin"], "order.line.update", {"orders_products_id": added_id, "quantity": 2})
    after_update_qty = float(result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {}).get("products_quantity", 0))
    check(after_update_qty == before_qty - 2, "order.line.update adjusts stock by the quantity delta", {"before": before_qty, "after": after_update_qty})
    remove_preview = result(call(tokens["admin"], "order.preview", {"action": "order.line.remove", "payload": {"orders_products_id": added_id}}))
    removed = result(call(tokens["admin"], "order.line.remove", {"orders_products_id": added_id, "confirm_token": remove_preview.get("confirm_token")}))
    restored_qty = float(result(call(tokens["operator"], "product.get", {"products_id": 1})).get("product", {}).get("products_quantity", 0))
    check(removed.get("ok") is True and restored_qty == before_qty, "order.line.remove restores stock", {"removed": removed, "restored": restored_qty})
    cross_cancel = result(call(tokens["operator"], "order.cancel.request", {"orders_id": 700001, "customers_id": 700001, "partial": True, "orders_products_id": 700002}))
    other_order_products = result(call(tokens["operator"], "order.get", {"orders_id": 700002})).get("products", [])
    check(cross_cancel.get("action") == "queued" and "removed" not in str(cross_cancel.get("customer_summary", "")).lower(), "partial cancel does not claim another order's line was removed", cross_cancel)
    check(len(other_order_products) == 1 and other_order_products[0].get("products_name") == "zctest product two", "partial cancel cannot remove another customer's order line", other_order_products)

    # Composite shipping selections resolve their module key before reading
    # module configuration when the historical rate is absent, and a later
    # method change refreshes the stored rate.
    fallback_totals = result(call(tokens["admin"], "order.totals.recalculate", {"orders_id": 700002})).get("totals", [])
    fallback_total_rows = [row for row in fallback_totals if row.get("class") == "ot_total"]
    fallback_tax_rows = [row for row in fallback_totals if row.get("class") == "ot_tax"]
    check(len(fallback_total_rows) == 1 and abs(float(fallback_total_rows[0]["value"]) - 11.35) < 0.001 and len(fallback_tax_rows) == 1 and abs(float(fallback_tax_rows[0]["value"]) - 1.35) < 0.001, "missing shipping tax rate falls back to the composite selection's module", fallback_totals)
    out_of_zone_totals = result(call(tokens["admin"], "order.totals.recalculate", {"orders_id": 700005})).get("totals", [])
    out_of_zone_total_rows = [row for row in out_of_zone_totals if row.get("class") == "ot_total"]
    out_of_zone_tax_rows = [row for row in out_of_zone_totals if row.get("class") == "ot_tax"]
    check(len(out_of_zone_total_rows) == 1 and abs(float(out_of_zone_total_rows[0]["value"]) - 11.0) < 0.001 and len(out_of_zone_tax_rows) == 1 and abs(float(out_of_zone_tax_rows[0]["value"]) - 1.0) < 0.001, "store-basis shipping tax is zero outside the store zone", out_of_zone_totals)
    set_table = result(call(tokens["admin"], "order.shipping.method.set", {"orders_id": 700001, "module": "table_best", "title": "Table Rate (Best Way):", "cost": 5}))
    check(set_table.get("ok") is True, "shipping method accepts a composite selection id", set_table)
    table_order = result(call(tokens["operator"], "order.get", {"orders_id": 700001}))
    table_totals = table_order.get("totals", [])
    table_total_rows = [row for row in table_totals if row.get("class") == "ot_total"]
    table_tax_rows = [row for row in table_totals if row.get("class") == "ot_tax"]
    check(len(table_total_rows) == 1 and abs(float(table_total_rows[0]["value"]) - 11.35) < 0.001 and len(table_tax_rows) == 1 and abs(float(table_tax_rows[0]["value"]) - 1.35) < 0.001, "composite shipping selection uses its module tax rate", table_totals)
    set_flat = result(call(tokens["admin"], "order.shipping.method.set", {"orders_id": 700001, "module": "flat", "title": "Flat Rate:", "cost": 5}))
    check(set_flat.get("ok") is True, "shipping method can switch back to an untaxed module", set_flat)
    flat_totals = result(call(tokens["operator"], "order.get", {"orders_id": 700001})).get("totals", [])
    flat_total_rows = [row for row in flat_totals if row.get("class") == "ot_total"]
    flat_tax_rows = [row for row in flat_totals if row.get("class") == "ot_tax"]
    check(len(flat_total_rows) == 1 and abs(float(flat_total_rows[0]["value"]) - 11.0) < 0.001 and len(flat_tax_rows) == 1 and abs(float(flat_tax_rows[0]["value"]) - 1.0) < 0.001, "shipping method change refreshes the stored tax rate", flat_totals)

    # A partially cancelled line is refunded for the amount actually removed
    # from the order: merchandise, its tax, and any one-time line charge.
    partial_cancel = result(call(tokens["admin"], "order.cancel.request", {
        "orders_id": 700003,
        "customers_id": 700003,
        "partial": True,
        "orders_products_id": 700003,
    }))
    refund_amount = partial_cancel.get("refund", {}).get("amount")
    check(partial_cancel.get("action") == "line_removed_refund_pending" and refund_amount is not None and abs(float(refund_amount) - 13.20) < 0.001, "partial cancellation refund includes line tax and one-time charges", partial_cancel)

    # Historical order lines remain editable even when the catalog product has
    # since been deleted; stock restoration is skipped only for that missing
    # catalog row.
    deleted_fixture_product = result(call(tokens["admin"], "zctest.product.delete", {"products_id": 900001}))
    check(deleted_fixture_product.get("ok") is True, "fixture can delete the disposable catalog product", deleted_fixture_product)
    deleted_line_args = {"orders_products_id": 700004}
    deleted_line_preview = result(call(tokens["admin"], "order.preview", {"action": "order.line.remove", "payload": deleted_line_args}))
    deleted_line_args["confirm_token"] = deleted_line_preview["confirm_token"]
    deleted_line_result = result(call(tokens["admin"], "order.line.remove", deleted_line_args))
    check(deleted_line_result.get("ok") is True, "order lines remain removable after their catalog product is deleted", deleted_line_result)

    # Destructive customer/category operations leave related rows usable rather
    # than pointing at the deleted record.
    replacement_address = result(call(tokens["admin"], "customer.address.add", {"customers_id": 700002, "address": {"firstname": "Zctest", "lastname": "two", "street_address": "2 Test St", "postcode": "10001", "city": "Test", "state": "FL", "country_id": 223, "zone_id": 19}}))
    replacement_address_id = int(replacement_address.get("address_book_id") or 0)
    delete_address_args = {"address_book_id": 700002}
    delete_address_preview = result(call(tokens["admin"], "order.preview", {"action": "customer.address.delete", "payload": delete_address_args}))
    delete_address_args["confirm_token"] = delete_address_preview.get("confirm_token")
    delete_address_result = result(call(tokens["admin"], "customer.address.delete", delete_address_args))
    customer_after_address_delete = result(call(tokens["operator"], "customer.get", {"customers_id": 700002})).get("customer", {})
    check(delete_address_result.get("ok") is True and replacement_address_id > 0 and int(customer_after_address_delete.get("customers_default_address_id") or 0) == replacement_address_id, "deleting the default address assigns an existing replacement", {"result": delete_address_result, "customer": customer_after_address_delete})
    parent_category = result(call(tokens["admin"], "category.create", {"name": "zctest delete parent", "parent_id": 0}))
    parent_category_id = int(parent_category.get("categories_id") or 0)
    child_category = result(call(tokens["admin"], "category.create", {"name": "zctest delete child", "parent_id": parent_category_id}))
    child_category_id = int(child_category.get("categories_id") or 0)
    delete_category_args = {"categories_id": parent_category_id, "force": True}
    delete_category_preview = result(call(tokens["admin"], "order.preview", {"action": "category.delete", "payload": delete_category_args}))
    delete_category_args["confirm_token"] = delete_category_preview.get("confirm_token")
    delete_category_result = result(call(tokens["admin"], "category.delete", delete_category_args))
    root_categories = result(call(tokens["operator"], "category.tree", {"parent_id": 0})).get("categories", [])
    reparented = [row for row in root_categories if int(row.get("categories_id") or 0) == child_category_id]
    check(delete_category_result.get("ok") is True and len(reparented) == 1, "forced category delete reparents its subcategories", {"result": delete_category_result, "categories_id": child_category_id})

    # The packaged example mutation demonstrates dry-run, payload-bound
    # confirmation, and exactly one real change after confirmation.
    example_args = {"orders_id": 700002, "comment": "zctest example extension note"}
    before_example = len(result(call(tokens["operator"], "order.get", {"orders_id": 700002})).get("status_history", []))
    dry = result(call(tokens["operator"], "example.order_note.add", example_args | {"dry_run": True}))
    example_token = dry.get("confirm_token")
    check(dry.get("dry_run") is True and bool(example_token), "example extension: the mutation dry run mints a confirmation token", dry)
    after_dry = len(result(call(tokens["operator"], "order.get", {"orders_id": 700002})).get("status_history", []))
    check(after_dry == before_example, "example extension: the mutation dry run changes nothing")
    unconfirmed = call(tokens["operator"], "example.order_note.add", example_args)
    check(refused(unconfirmed), "example extension: an unconfirmed mutation is refused", unconfirmed)
    confirmed = result(call(tokens["operator"], "example.order_note.add", example_args | {"confirm_token": example_token}))
    check(confirmed.get("ok") is True, "example extension: the confirmed mutation runs", confirmed)
    example_history = result(call(tokens["operator"], "order.get", {"orders_id": 700002})).get("status_history", [])
    example_notes = [h for h in example_history if h.get("comments") == "zctest example extension note"]
    check(len(example_notes) == 1 and str(example_notes[0]["customer_notified"]) == "-1", "example extension: exactly one private note was added", example_history)

    # The four formerly-writing dry-run tools leave the review queues alone.
    before_fact_drafts = len(result(call(tokens["operator"], "kb.fact.list", {"status": "all"})).get("drafts", []))
    call(tokens["operator"], "kb.fact.propose", {"claim": "zctest dry-run fact", "evidence": {"tool": "store.ping"}, "dry_run": True})
    call(tokens["operator"], "kb.fact.decide", {"draft_id": 1, "decision": "rejected", "dry_run": True})
    after_fact_drafts = len(result(call(tokens["operator"], "kb.fact.list", {"status": "all"})).get("drafts", []))
    check(after_fact_drafts == before_fact_drafts, "kb fact dry runs do not write drafts", {"before": before_fact_drafts, "after": after_fact_drafts})
    before_improvements = len(result(call(tokens["operator"], "improvement.list", {"status": "all"})).get("drafts", []))
    call(tokens["operator"], "improvement.propose", {"kind": "topic_gap", "claim": "zctest dry-run improvement", "dry_run": True})
    call(tokens["operator"], "improvement.decide", {"draft_id": 1, "decision": "rejected", "dry_run": True})
    after_improvements = len(result(call(tokens["operator"], "improvement.list", {"status": "all"})).get("drafts", []))
    check(after_improvements == before_improvements, "improvement dry runs do not write drafts", {"before": before_improvements, "after": after_improvements})

    # Every tool must answer, the ones that change something as a dry run. It
    # may refuse the arguments, but must not stop with a PHP or database error.
    values = {"orders_id": 700001, "customers_id": 700001, "products_id": 1, "product_id": 1, "categories_id": 1, "category_id": 1,
              "email": "zctest-mcp-one@example.com", "customer_email": "zctest-mcp-one@example.com", "query": "zctest", "limit": 5,
              "code": "zctest", "coupon_code": "zctest", "topic_id": "order-cancel", "id": "order-cancel", "language_id": 1,
              "price": 10, "action": "order.line.remove", "payload": {"orders_id": 700001}}
    for name, tool in sorted(listed["admin"].items()):
        if tool["mutates"]:
            continue
        properties = tool["inputSchema"].get("properties") or {}
        arguments = {key: values[key] for key in properties if key in values}
        answer = call(tokens["admin"], name, arguments)
        check("result" in answer, f"{name} answers", answer)
    for name, tool in sorted(listed["admin"].items()):
        if tool["mutates"]:
            properties = tool["inputSchema"].get("properties") or {}
            arguments = {key: values.get(key, {"integer": 1, "number": 1, "boolean": True, "object": {}, "array": []}.get(spec.get("type"), "zctest")) for key, spec in properties.items()}
            answer = call(tokens["admin"], name, arguments | {"dry_run": True})
            check("result" in answer, f"{name} answers a dry run", answer)

    # Settings and discovery.
    save = {"enabled": "true", "public_enabled": "false", "dry_run": "false"}
    submit("save_settings", save | {"public_enabled": "true"})
    check(list(names(rpc(None, "tools/list"))) == ["store.ping"], "public: only store.ping is offered without a token")
    check(refused(call(None, "order.get", {"orders_id": 700001})), "public: an order is refused")
    answer = requests.get(BASE + ".well-known/mcp.json", auth=BASIC, timeout=60, verify=False)
    discovery = answer.json() if answer.status_code == 200 else {}
    check(ENDPOINT in answer.text.replace("\\/", "/") and discovery.get("other_plugin", {}).get("endpoint") == "https://example.test/mcp", "public: discovery merges MCP data with another plugin", (answer.status_code, answer.text[:300]))

    # A configured custom endpoint filename is MCP-owned discovery data too:
    # repeated writes replace it rather than appending duplicates, and disabling
    # public discovery removes it while preserving foreign plugin data.
    custom_endpoint = BASE + "zctest_custom_mcp.php"
    endpoint_config = result(call(tokens["admin"], "zctest.config.set", {"key": "ZEN_CART_MCP_ENDPOINT_PATH", "value": "zctest_custom_mcp.php"}))
    check(endpoint_config.get("ok") is True, "fixture can configure a custom endpoint filename", endpoint_config)
    submit("save_settings", save | {"public_enabled": "true"})
    answer = requests.get(BASE + ".well-known/mcp.json", auth=BASIC, timeout=60, verify=False)
    discovery = answer.json() if answer.status_code == 200 else {}
    endpoint_urls = [endpoint.get("url") for endpoint in discovery.get("endpoints", []) if isinstance(endpoint, dict)]
    check(custom_endpoint in endpoint_urls and ENDPOINT not in endpoint_urls and discovery.get("other_plugin", {}).get("endpoint") == "https://example.test/mcp", "public: discovery recognizes the configured endpoint as MCP-owned", (answer.status_code, endpoint_urls))
    submit("save_settings", save | {"public_enabled": "true"})
    answer = requests.get(BASE + ".well-known/mcp.json", auth=BASIC, timeout=60, verify=False)
    discovery = answer.json() if answer.status_code == 200 else {}
    endpoint_urls = [endpoint.get("url") for endpoint in discovery.get("endpoints", []) if isinstance(endpoint, dict)]
    check(endpoint_urls.count(custom_endpoint) == 1, "public: repeated discovery writes do not duplicate a custom endpoint", endpoint_urls)

    submit("save_settings", save)
    check(rpc(None, "tools/list")["http"] == 401, "public off: a token is needed again")
    answer = requests.get(BASE + ".well-known/mcp.json", auth=BASIC, timeout=60, verify=False)
    discovery = answer.json() if answer.status_code == 200 else {}
    discovery_text = answer.text.replace("\\/", "/")
    check(answer.status_code == 200 and discovery.get("other_plugin", {}).get("endpoint") == "https://example.test/mcp" and ENDPOINT not in discovery_text and custom_endpoint not in discovery_text, "public off: MCP discovery is removed without deleting another plugin", (answer.status_code, answer.text[:300]))
    endpoint_config = result(call(tokens["admin"], "zctest.config.set", {"key": "ZEN_CART_MCP_ENDPOINT_PATH", "value": "zen_cart_mcp.php"}))
    check(endpoint_config.get("ok") is True, "fixture restores the default endpoint filename", endpoint_config)
    submit("save_settings", save | {"dry_run": "true"})
    before = len(history())
    call(tokens["operator"], "order.comment.add", {"orders_id": 700001, "comment": "zctest store dry run"})
    check(len(history()) == before, "the store's dry-run setting stops changes")
    submit("save_settings", save | {"enabled": "false"})
    check(rpc(tokens["operator"], "tools/list")["http"] == 503, "switched off: the endpoint refuses every call")
    submit("save_settings", save)
    check(rpc(tokens["operator"], "tools/list")["http"] == 200, "switched on: the endpoint answers again")

    page.goto(settings_url)
    page.locator("tr", has_text="zctest operator").locator('button[type="submit"]').click()
    page.wait_for_load_state("load")
    check(rpc(tokens["operator"], "tools/list")["http"] == 401, "a revoked token is refused")
    check(rpc(tokens["admin"], "tools/list")["http"] == 200, "the other tokens still work")
    page.goto(ADMIN + "index.php?cmd=zen_cart_mcp_audit")
    check("order.comment.add" in page.locator("body").inner_text(), "the audit page shows the calls")
    page.screenshot(path=os.path.join(os.environ["ZCTEST_ARTIFACT_DIR"], "mcp-audit.png"))
    browser.close()

print(f"\n{'OK' if failures == 0 else 'FAILED'}: {failures} failure(s)")
sys.exit(1 if failures else 0)
