<?php
/* Copyright (C) 2026		Kevin Bataille		<kevin.bataille@cyanet.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

use Luracast\Restler\RestException;
// Docblock alias only. swagger-php is a dev dependency, so the class never
// loads in production and the use statement stays inert there.
use OpenApi\Annotations as OA;

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

require_once __DIR__.'/serializer.class.php';
require_once __DIR__.'/invoiceinput.class.php';
require_once __DIR__.'/recurringinvoiceinput.class.php';
require_once __DIR__.'/orderinput.class.php';
require_once __DIR__.'/documentdownload.class.php';
require_once __DIR__.'/idempotency.class.php';
require_once __DIR__.'/ratelimit.class.php';
require_once __DIR__.'/listquery.class.php';
require_once __DIR__.'/compat.class.php';

/**
 * API class for the Restplus bridge endpoints.
 *
 * Core discovery maps the first URL segment to this class through the file
 * name, so api_restplus.class.php becomes the /restplus route root.
 * Each method carries its own @url annotation with the /v1/ prefix.
 * Authentication and error serialization are the core ones, inherited from
 * DolibarrApi and Restler. Errors are thrown as RestException only.
 * The @param tags of routed methods stay plain (array, int). Restler
 * parses them at runtime and crashes on union or generic syntax, so the
 * detailed shapes live in the description text instead.
 *
 * @access protected
 * @class DolibarrApiAccess {@requires user,external}
 *
 * @OA\Info(
 *     title="Dolibarr Restplus API",
 *     version="1.0.0",
 *     description="Signed webhooks, create-with-lines, idempotency keys and raw document download for Dolibarr. Money fields are integer minor units (cents) in both directions. Response dates are ISO 8601 UTC; input dates accept epoch, Y-m-d H:i:s or ISO 8601. Null means omitted."
 * )
 * @OA\Server(url="https://example.com/api/index.php", description="Dolibarr API entry point. Paths below are relative to it.")
 * @OA\SecurityScheme(securityScheme="dolapikey", type="apiKey", in="header", name="DOLAPIKEY", description="Standard Dolibarr API key. Rights are the core rights of the mirrored operation.")
 * @OA\OpenApi(security={{"dolapikey": {}}})
 *
 * @OA\Schema(
 *     schema="Error",
 *     description="Restler error envelope, the core Dolibarr API error format",
 *     @OA\Property(property="error", type="object",
 *         @OA\Property(property="code", type="integer", example=404),
 *         @OA\Property(property="message", type="string", example="Invoice with id=123 not found"),
 *         @OA\Property(property="errors", type="array", description="Validation detail, present on 400 when several fields are invalid", @OA\Items(type="string"))
 *     )
 * )
 * @OA\Schema(
 *     schema="Paging",
 *     description="Paging block carried by every list response. Navigation URLs are absolute and preserve the active query params. previousUrl and nextUrl are null at the edges.",
 *     @OA\Property(property="page", type="integer"),
 *     @OA\Property(property="pageSize", type="integer"),
 *     @OA\Property(property="total", type="integer"),
 *     @OA\Property(property="pageCount", type="integer"),
 *     @OA\Property(property="firstUrl", type="string", format="uri"),
 *     @OA\Property(property="previousUrl", type="string", format="uri", nullable=true),
 *     @OA\Property(property="nextUrl", type="string", format="uri", nullable=true),
 *     @OA\Property(property="lastUrl", type="string", format="uri")
 * )
 * @OA\Schema(
 *     schema="DeleteResult",
 *     description="Identity of a deleted resource",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="deleted", type="boolean", example=true)
 * )
 * @OA\Schema(
 *     schema="InvoiceLine",
 *     description="Serialized invoice line. Money fields are integer minor units.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="fk_product", type="integer"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="desc", type="string"),
 *     @OA\Property(property="product_type", type="integer"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="subprice", type="integer", description="Minor units"),
 *     @OA\Property(property="remise_percent", type="number", format="float"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="localtax1_tx", type="number", format="float"),
 *     @OA\Property(property="localtax2_tx", type="number", format="float"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="rang", type="integer"),
 *     @OA\Property(property="date_start", type="string", format="date-time"),
 *     @OA\Property(property="date_end", type="string", format="date-time"),
 *     @OA\Property(property="fk_parent_line", type="integer"),
 *     @OA\Property(property="situation_percent", type="number", format="float"),
 *     @OA\Property(property="ref_ext", type="string")
 * )
 * @OA\Schema(
 *     schema="Invoice",
 *     description="Serialized invoice. Money fields are integer minor units, dates ISO 8601 UTC. lines and thirdparty appear only when requested or when the endpoint returns them nested.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="ref_client", type="string"),
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="statut", type="integer"),
 *     @OA\Property(property="type", type="integer"),
 *     @OA\Property(property="date", type="string", format="date-time"),
 *     @OA\Property(property="date_pointoftax", type="string", format="date-time"),
 *     @OA\Property(property="date_lim_reglement", type="string", format="date-time"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="total_localtax1", type="integer", description="Minor units"),
 *     @OA\Property(property="total_localtax2", type="integer", description="Minor units"),
 *     @OA\Property(property="revenuestamp", type="integer", description="Minor units"),
 *     @OA\Property(property="retained_warranty", type="integer", description="Minor units"),
 *     @OA\Property(property="fk_project", type="integer"),
 *     @OA\Property(property="cond_reglement_id", type="integer"),
 *     @OA\Property(property="mode_reglement_id", type="integer"),
 *     @OA\Property(property="fk_account", type="integer"),
 *     @OA\Property(property="fk_incoterms", type="integer"),
 *     @OA\Property(property="location_incoterms", type="string"),
 *     @OA\Property(property="fk_facture_source", type="integer"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="model_pdf", type="string"),
 *     @OA\Property(property="multicurrency_code", type="string"),
 *     @OA\Property(property="multicurrency_tx", type="number", format="float"),
 *     @OA\Property(property="multicurrency_total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="multicurrency_total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="multicurrency_total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="import_key", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/InvoiceLine")),
 *     @OA\Property(property="thirdparty", ref="#/components/schemas/Thirdparty")
 * )
 * @OA\Schema(
 *     schema="Thirdparty",
 *     description="Serialized thirdparty. contacts appears only on the single read with include=contacts.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="nom", type="string"),
 *     @OA\Property(property="name_alias", type="string"),
 *     @OA\Property(property="email", type="string"),
 *     @OA\Property(property="phone", type="string"),
 *     @OA\Property(property="client", type="integer"),
 *     @OA\Property(property="fournisseur", type="integer"),
 *     @OA\Property(property="datec", type="string", format="date-time"),
 *     @OA\Property(property="contacts", type="array", @OA\Items(ref="#/components/schemas/Contact"))
 * )
 * @OA\Schema(
 *     schema="Contact",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="lastname", type="string"),
 *     @OA\Property(property="firstname", type="string"),
 *     @OA\Property(property="email", type="string"),
 *     @OA\Property(property="phone_pro", type="string"),
 *     @OA\Property(property="phone_perso", type="string"),
 *     @OA\Property(property="phone_mobile", type="string"),
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="datec", type="string", format="date-time")
 * )
 * @OA\Schema(
 *     schema="RecurringInvoiceLine",
 *     description="Serialized recurring invoice line. Money fields are integer minor units.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="fk_product", type="integer"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="desc", type="string"),
 *     @OA\Property(property="product_type", type="integer"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="subprice", type="integer", description="Minor units"),
 *     @OA\Property(property="remise_percent", type="number", format="float"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="localtax1_tx", type="number", format="float"),
 *     @OA\Property(property="localtax2_tx", type="number", format="float"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="rang", type="integer"),
 *     @OA\Property(property="info_bits", type="integer"),
 *     @OA\Property(property="special_code", type="integer"),
 *     @OA\Property(property="fk_parent_line", type="integer"),
 *     @OA\Property(property="fk_unit", type="integer"),
 *     @OA\Property(property="date_start_fill", type="integer"),
 *     @OA\Property(property="date_end_fill", type="integer"),
 *     @OA\Property(property="pa_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="fk_fournprice", type="integer"),
 *     @OA\Property(property="vat_src_code", type="string")
 * )
 * @OA\Schema(
 *     schema="RecurringInvoice",
 *     description="Serialized recurring invoice (template). Money fields are integer minor units, dates ISO 8601 UTC. lines travel nested.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="title", type="string"),
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="suspended", type="integer"),
 *     @OA\Property(property="subtype", type="integer"),
 *     @OA\Property(property="frequency", type="integer"),
 *     @OA\Property(property="unit_frequency", type="string", enum={"d","m","y"}),
 *     @OA\Property(property="date_when", type="string", format="date-time"),
 *     @OA\Property(property="date_last_gen", type="string", format="date-time"),
 *     @OA\Property(property="nb_gen_done", type="integer"),
 *     @OA\Property(property="nb_gen_max", type="integer"),
 *     @OA\Property(property="auto_validate", type="integer"),
 *     @OA\Property(property="generate_pdf", type="integer"),
 *     @OA\Property(property="usenewprice", type="integer"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="total_localtax1", type="integer", description="Minor units"),
 *     @OA\Property(property="total_localtax2", type="integer", description="Minor units"),
 *     @OA\Property(property="fk_project", type="integer"),
 *     @OA\Property(property="cond_reglement_id", type="integer"),
 *     @OA\Property(property="mode_reglement_id", type="integer"),
 *     @OA\Property(property="date_lim_reglement", type="string", format="date-time"),
 *     @OA\Property(property="model_pdf", type="string"),
 *     @OA\Property(property="rule_for_lines_dates", type="string"),
 *     @OA\Property(property="multicurrency_code", type="string"),
 *     @OA\Property(property="multicurrency_tx", type="number", format="float"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/RecurringInvoiceLine"))
 * )
 * @OA\Schema(
 *     schema="OrderLine",
 *     description="Serialized order line. Money fields are integer minor units.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="fk_product", type="integer"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="desc", type="string"),
 *     @OA\Property(property="product_type", type="integer"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="subprice", type="integer", description="Minor units"),
 *     @OA\Property(property="remise_percent", type="number", format="float"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="localtax1_tx", type="number", format="float"),
 *     @OA\Property(property="localtax2_tx", type="number", format="float"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="rang", type="integer"),
 *     @OA\Property(property="date_start", type="string", format="date-time"),
 *     @OA\Property(property="date_end", type="string", format="date-time"),
 *     @OA\Property(property="fk_parent_line", type="integer"),
 *     @OA\Property(property="info_bits", type="integer"),
 *     @OA\Property(property="special_code", type="integer"),
 *     @OA\Property(property="fk_unit", type="integer"),
 *     @OA\Property(property="vat_src_code", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="pa_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="fk_fournprice", type="integer")
 * )
 * @OA\Schema(
 *     schema="Order",
 *     description="Serialized order. Money fields are integer minor units, dates ISO 8601 UTC. lines and thirdparty appear only when requested or when the endpoint returns them nested.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="ref_client", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="status", type="integer"),
 *     @OA\Property(property="date_commande", type="string", format="date-time"),
 *     @OA\Property(property="date_validation", type="string", format="date-time"),
 *     @OA\Property(property="delivery_date", type="string", format="date-time"),
 *     @OA\Property(property="date_creation", type="string", format="date-time"),
 *     @OA\Property(property="date_modification", type="string", format="date-time"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="total_localtax1", type="integer", description="Minor units"),
 *     @OA\Property(property="total_localtax2", type="integer", description="Minor units"),
 *     @OA\Property(property="fk_project", type="integer"),
 *     @OA\Property(property="cond_reglement_id", type="integer"),
 *     @OA\Property(property="mode_reglement_id", type="integer"),
 *     @OA\Property(property="availability_id", type="integer"),
 *     @OA\Property(property="demand_reason_id", type="integer"),
 *     @OA\Property(property="fk_account", type="integer"),
 *     @OA\Property(property="deposit_percent", type="number", format="float"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="model_pdf", type="string"),
 *     @OA\Property(property="fk_incoterms", type="integer"),
 *     @OA\Property(property="location_incoterms", type="string"),
 *     @OA\Property(property="shipping_method_id", type="integer"),
 *     @OA\Property(property="warehouse_id", type="integer"),
 *     @OA\Property(property="fk_delivery_address", type="integer"),
 *     @OA\Property(property="source", type="integer"),
 *     @OA\Property(property="billed", type="integer"),
 *     @OA\Property(property="multicurrency_code", type="string"),
 *     @OA\Property(property="multicurrency_tx", type="number", format="float"),
 *     @OA\Property(property="multicurrency_total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="multicurrency_total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="multicurrency_total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/OrderLine")),
 *     @OA\Property(property="thirdparty", ref="#/components/schemas/Thirdparty")
 * )
 * @OA\Schema(
 *     schema="InvoiceLineInput",
 *     description="Invoice line input. Field names mirror the core POST /invoices/{id}/lines contract. Money fields are integer minor units. Unknown fields are rejected with 400.",
 *     @OA\Property(property="desc", type="string"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="subprice", type="integer", description="Minor units"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="fk_product", type="integer"),
 *     @OA\Property(property="remise_percent", type="number", format="float"),
 *     @OA\Property(property="date_start", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601"),
 *     @OA\Property(property="date_end", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601")
 * )
 * @OA\Schema(
 *     schema="InvoiceInput",
 *     description="Invoice create input. Header field names mirror the core POST /invoices contract; every core header field name is accepted. Unknown fields are rejected with 400, and every validation error is collected into a single 400 response.",
 *     required={"socid"},
 *     @OA\Property(property="socid", type="integer", description="Thirdparty rowid"),
 *     @OA\Property(property="date", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601"),
 *     @OA\Property(property="ref_client", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="note_private", type="string"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="model_pdf", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/InvoiceLineInput"))
 * )
 * @OA\Schema(
 *     schema="RecurringInvoiceLineInput",
 *     description="Recurring invoice line input. Money fields are integer minor units. Unknown fields are rejected with 400.",
 *     @OA\Property(property="desc", type="string"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="subprice", type="integer", description="Minor units"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="fk_product", type="integer"),
 *     @OA\Property(property="date_start_fill", type="integer"),
 *     @OA\Property(property="date_end_fill", type="integer")
 * )
 * @OA\Schema(
 *     schema="RecurringInvoiceInput",
 *     description="Recurring invoice create or update input. Unknown fields are rejected with 400. On update, only the provided fields change and a provided lines array replaces the existing lines wholesale.",
 *     required={"socid","title"},
 *     @OA\Property(property="socid", type="integer", description="Thirdparty rowid"),
 *     @OA\Property(property="title", type="string"),
 *     @OA\Property(property="frequency", type="integer"),
 *     @OA\Property(property="unit_frequency", type="string", enum={"d","m","y"}, description="Mandatory when frequency is set"),
 *     @OA\Property(property="date_when", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601"),
 *     @OA\Property(property="nb_gen_max", type="integer"),
 *     @OA\Property(property="auto_validate", type="integer"),
 *     @OA\Property(property="generate_pdf", type="integer"),
 *     @OA\Property(property="suspended", type="integer"),
 *     @OA\Property(property="usenewprice", type="integer"),
 *     @OA\Property(property="subtype", type="integer"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="model_pdf", type="string"),
 *     @OA\Property(property="fk_projet", type="integer"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/RecurringInvoiceLineInput"))
 * )
 * @OA\Schema(
 *     schema="OrderLineInput",
 *     description="Order line input. Field names mirror the core POST /orders/{id}/lines contract. Money fields are integer minor units. Unknown fields are rejected with 400.",
 *     @OA\Property(property="desc", type="string"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="subprice", type="integer", description="Minor units"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="fk_product", type="integer"),
 *     @OA\Property(property="remise_percent", type="number", format="float"),
 *     @OA\Property(property="date_start", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601"),
 *     @OA\Property(property="date_end", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601")
 * )
 * @OA\Schema(
 *     schema="OrderInput",
 *     description="Order create or update input. Header field names mirror the core POST /orders contract; every core header field name is accepted. Unknown fields are rejected with 400. On update, only the provided fields change and a provided lines array replaces the existing lines wholesale (draft orders only).",
 *     required={"socid"},
 *     @OA\Property(property="socid", type="integer", description="Thirdparty rowid"),
 *     @OA\Property(property="date_commande", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601"),
 *     @OA\Property(property="delivery_date", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601"),
 *     @OA\Property(property="ref_client", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="fk_project", type="integer"),
 *     @OA\Property(property="source", type="integer"),
 *     @OA\Property(property="note_private", type="string"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="model_pdf", type="string"),
 *     @OA\Property(property="cond_reglement_id", type="integer"),
 *     @OA\Property(property="mode_reglement_id", type="integer"),
 *     @OA\Property(property="multicurrency_code", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/OrderLineInput"))
 * )
 * @OA\Schema(
 *     schema="WebhookEvent",
 *     description="Stripe-style webhook envelope. Delivery is at-least-once and ordering is not guaranteed: deduplicate on id, also carried in the X-Restplus-Event-Id header. Every delivery is signed with X-Restplus-Signature (HMAC-SHA256 of <timestamp>.<raw body>). data.object uses the same whitelist serializer as the REST responses; deleted events shrink to identity fields.",
 *     @OA\Property(property="id", type="string", example="evt_9f2c7a41-b6d8-4c3e-8a1f-5d2e7c9a0b41"),
 *     @OA\Property(property="type", type="string", example="invoice.created", description="One of the 29 trigger-derived event types (invoice.*, thirdparty.*, contact.*, recurringinvoice.*, order.*), or ping"),
 *     @OA\Property(property="created", type="string", format="date-time"),
 *     @OA\Property(property="data", type="object",
 *         @OA\Property(property="object", type="object", description="Serialized resource, same shape as the REST response schemas")
 *     )
 * )
 */
class Restplus extends DolibarrApi
{
	/** @var string Route identifier scoping idempotency keys for invoice creation */
	private const IDEMPOTENCY_ENDPOINT_INVOICE = 'v1/invoices';

	/** @var array<string,string> Invoice list sort whitelist, public name to SQL column */
	private const INVOICE_SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'date' => 't.date',
		'total_ht' => 't.total_ht',
		'total_ttc' => 't.total_ttc',
	];

	/** @var array<string,string> Thirdparty list sort whitelist, public name to SQL column */
	private const THIRDPARTY_SORTFIELDS = [
		'rowid' => 't.rowid',
		'nom' => 't.nom',
		'name_alias' => 't.name_alias',
		'email' => 't.email',
		'datec' => 't.datec',
	];

	/** @var string Route identifier scoping idempotency keys for recurring invoice creation */
	private const IDEMPOTENCY_ENDPOINT_RECURRING_INVOICE = 'v1/recurring-invoices';

	/** @var array<string,string> Recurring invoice list sort whitelist, public name to SQL column */
	private const RECURRING_INVOICE_SORTFIELDS = [
		'rowid' => 't.rowid',
		'title' => 't.titre',
		'date_when' => 't.date_when',
		'total_ttc' => 't.total_ttc',
	];

	/** @var string Route identifier scoping idempotency keys for order creation */
	private const IDEMPOTENCY_ENDPOINT_ORDER = 'v1/orders';

	/** @var array<string,string> Order list sort whitelist, public name to SQL column */
	private const ORDER_SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'ref_client' => 't.ref_client',
		'date' => 't.date_commande',
		'total_ht' => 't.total_ht',
		'total_ttc' => 't.total_ttc',
	];

	/**
	 * @var RestplusSerializer Shared whitelist serializer for every resource shape
	 */
	private RestplusSerializer $serializer;

	/**
	 * Constructor.
	 *
	 * Core API classes take no argument here because Restler instantiates
	 * the class without parameters, so the database handler comes from the global scope.
	 */
	public function __construct()
	{
		global $db;
		$this->db = $db;
		$this->serializer = new RestplusSerializer();
	}

	/**
	 * Download a document as raw bytes with proper headers.
	 *
	 * Query parameters mirror the core download endpoint: modulepart,
	 * original_file and an optional subdir joined ahead of original_file.
	 * Access checks mirror core as well, so a consumer switches by changing
	 * one path segment only. Parameters are read with GETPOST because the
	 * module convention forbids raw superglobals.
	 *
	 * @url GET v1/documents/download
	 *
	 * @throws RestException 400 Bad value for parameter modulepart or original_file
	 * @throws RestException 403 Access denied
	 * @throws RestException 404 File not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/documents/download",
	 *     summary="Download a document as raw bytes with proper headers",
	 *     description="Drop-in replacement for the core download endpoint, which returns a base64 JSON envelope. Parameters and access checks mirror core.",
	 *     @OA\Parameter(name="modulepart", in="query", required=true, description="Module part, e.g. facture", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="original_file", in="query", required=true, description="Relative file path, e.g. FA2412-0001/FA2412-0001.pdf", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="subdir", in="query", description="Optional subdirectory joined ahead of original_file", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Raw file bytes with Content-Type, Content-Disposition and Content-Length headers",
	 *         @OA\MediaType(mediaType="application/octet-stream", @OA\Schema(type="string", format="binary"))
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter modulepart or original_file", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Access denied, including path traversal attempts", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="File not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getDocumentDownload()
	{
		global $conf;

		// The API bootstrap loads files.lib.php but not security.lib.php.
		// checkUserAccessToDocumentObject lives there on the versions that
		// have it, so the require stays local to this endpoint.
		require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';

		// The nohtml filter keeps traversal sequences intact on purpose.
		// The path safety check below rejects them with a 403 like core does.
		// A stricter filter would silently rewrite traversal attempts into other paths.
		$modulepart = GETPOST('modulepart', 'alpha');
		$original_file = GETPOST('original_file', 'nohtml');
		$subdir = GETPOST('subdir', 'nohtml');

		RestplusDocumentDownload::assertRequiredParams($modulepart, $original_file);
		$modulepart = RestplusDocumentDownload::normalizeModulepart($modulepart, !empty(DolibarrApiAccess::$user->admin));

		$relativefile = RestplusDocumentDownload::buildRelativeFile($original_file, $subdir);

		$entity = $conf->entity;
		$check_access = dol_check_secure_access_document($modulepart, $relativefile, $entity, DolibarrApiAccess::$user, '', 'read');
		$accessallowed = $check_access['accessallowed'];
		$sqlprotectagainstexternals = $check_access['sqlprotectagainstexternals'];
		$original_file = $check_access['original_file'];

		RestplusDocumentDownload::assertSafePath($original_file);
		if (!$accessallowed) {
			throw new RestException(403);
		}
		if (!RestplusDocumentDownload::checkObjectAccess(DolibarrApiAccess::$user, $modulepart, $relativefile)) {
			throw new RestException(403, 'Access not allowed to the object of this document');
		}

		// External users only receive documents of their own thirdparty.
		// The core lookup returns the SQL that enforces this restriction.
		if (DolibarrApiAccess::$user->socid > 0) {
			if ($sqlprotectagainstexternals) {
				$resql = $this->db->query($sqlprotectagainstexternals);
				if ($resql) {
					$num = $this->db->num_rows($resql);
					$i = 0;
					while ($i < $num) {
						$obj = $this->db->fetch_object($resql);
						if (DolibarrApiAccess::$user->socid != $obj->fk_soc) {
							throw new RestException(403, 'Not allowed to download documents with such a ref');
						}
						$i++;
					}
				}
			}
		}

		$filename = basename($original_file);
		$original_file_osencoded = dol_osencode($original_file);

		if (!dol_is_file($original_file)) {
			dol_syslog("Try to download not found file ".$original_file_osencoded, LOG_WARNING);
			throw new RestException(404, 'File not found');
		}

		// The connection stays open on purpose. The handler is shared with
		// the Dolibarr shutdown code, which still queries through it, and
		// PHP returns it at script end anyway.

		// Restler would JSON encode any returned value. The bytes therefore
		// leave through direct headers and a streamed read. This mirrors the
		// PassThrough helper Restler uses for files outside the web root.
		// The exit stops the serializer from replacing the Content-Type header.
		header('Content-Type: '.dol_mimetype($filename));
		header('Content-Disposition: '.RestplusDocumentDownload::buildContentDisposition($filename));
		header('Content-Length: '.((int) dol_filesize($original_file)));
		readfileLowMemory($original_file_osencoded);
		exit;
	}

	/**
	 * List invoices with paging, filtering, sorting and on demand embeds.
	 *
	 * The paging block carries absolute navigation URLs, so a consumer walks
	 * the list without building query strings. Rights mirror the core list:
	 * an external user only sees their own thirdparty, and an internal user
	 * without the client voir right only sees their own sales perimeter.
	 * A zero match list answers 200 with an empty data array, because a list
	 * endpoint reports a collection, not a missing resource.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/invoices
	 *
	 * @throws RestException 400 Bad value for parameter status, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/invoices",
	 *     summary="List invoices with paging, filtering, sorting and on demand embeds",
	 *     description="A zero match list answers 200 with an empty data array. External users only see their own thirdparty.",
	 *     @OA\Parameter(name="page", in="query", description="Page index, default 0", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", description="Page size, default 100, max 1000", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"draft","validated","paid","cancelled"})),
	 *     @OA\Parameter(name="thirdparty_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","ref","date","total_ht","total_ttc"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Paged invoice list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Invoice")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter status, sortfield, sortorder or include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getInvoiceList()
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = GETPOST('status', 'nohtml');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = RestplusListQuery::normalizeSortfield(GETPOST('sortfield', 'nohtml'), self::INVOICE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder(GETPOST('sortorder', 'nohtml'));
		$include = RestplusListQuery::parseInclude(GETPOST('include', 'nohtml'), array('lines', 'thirdparty'));

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'facture AS t';
		$sql .= ' INNER JOIN '.$this->db->prefix().'societe AS s ON (s.rowid = t.fk_soc)';
		$sql .= ' WHERE t.entity IN ('.getEntity('invoice').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			// External users only see their own thirdparty, like the core list does.
			$sql .= ' AND t.fk_soc = '.((int) DolibarrApiAccess::$user->socid);
		} elseif ($thirdpartyId > 0) {
			$sql .= ' AND t.fk_soc = '.((int) $thirdpartyId);
		}
		if (!DolibarrApiAccess::$user->socid && !DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.fk_soc', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::invoiceStatusSql($status);

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving invoice list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving invoice list');
		}

		$invoices = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$invoice = new Facture($this->db);
			if ($invoice->fetch($obj->rowid) > 0) {
				$this->applyInvoiceLinesInclude($invoice, $include);
				$invoices[] = $invoice;
			}
		}
		$this->db->free($resql);

		// One query for every thirdparty of the page, instead of one per invoice.
		$thirdpartyBySocid = array();
		if (in_array('thirdparty', $include, true)) {
			$socids = array();
			foreach ($invoices as $invoice) {
				$socids[(int) $invoice->socid] = (int) $invoice->socid;
			}
			$thirdpartyBySocid = $this->fetchThirdpartiesBySocid(array_values($socids));
		}

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting invoice list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving invoice list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeInvoiceList($invoices, $thirdpartyBySocid),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/invoices'),
					$this->currentListParams(array('status', 'thirdparty_id', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one invoice with on demand embeds.
	 *
	 * @param int $id Invoice rowid
	 * @return array<string,mixed> Serialized invoice resource
	 *
	 * @url GET v1/invoices/{id}
	 *
	 * @throws RestException 400 Bad value for parameter include
	 * @throws RestException 403 Rights missing or access denied on the invoice
	 * @throws RestException 404 Invoice not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/invoices/{id}",
	 *     summary="Get one invoice with on demand embeds",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Invoice rowid", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized invoice", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=400, description="Bad value for parameter include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied on the invoice", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getInvoice($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$invoice = new Facture($this->db);
		if ($invoice->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
		}

		$include = RestplusListQuery::parseInclude(GETPOST('include', 'nohtml'), array('lines', 'thirdparty'));
		$this->applyInvoiceLinesInclude($invoice, $include);

		$thirdparty = null;
		if (in_array('thirdparty', $include, true) && $invoice->socid > 0) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($invoice->socid) <= 0) {
				$thirdparty = null;
			}
		}

		return $this->serializer->serializeInvoice($invoice, $thirdparty);
	}

	/**
	 * List thirdparties with paging, filtering and sorting.
	 *
	 * The list supports no include parameter. Embedding contacts would cost
	 * one query per row, and the single thirdparty endpoint covers that need.
	 * Rights mirror the core list, including the external user restriction.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/thirdparties
	 *
	 * @throws RestException 400 Bad value for parameter status, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/thirdparties",
	 *     summary="List thirdparties with paging, filtering and sorting",
	 *     description="No include parameter on the list: embedding contacts would cost one query per row. Use the single read below.",
	 *     @OA\Parameter(name="page", in="query", description="Page index, default 0", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", description="Page size, default 100, max 1000", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"active","inactive"})),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","nom","name_alias","email","datec"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Response(response=200, description="Paged thirdparty list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Thirdparty")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter status, sortfield, sortorder or include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getThirdpartyList()
	{
		if (!DolibarrApiAccess::$user->hasRight('societe', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = GETPOST('status', 'nohtml');
		$sortfield = RestplusListQuery::normalizeSortfield(GETPOST('sortfield', 'nohtml'), self::THIRDPARTY_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder(GETPOST('sortorder', 'nohtml'));
		RestplusListQuery::parseInclude(GETPOST('include', 'nohtml'), array());

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'societe AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('societe').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			$sql .= ' AND t.rowid = '.((int) DolibarrApiAccess::$user->socid);
		} elseif (!DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.rowid', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::thirdpartyStatusSql($status);

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving thirdparty list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving thirdparty list');
		}

		$thirdparties = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($obj->rowid) > 0) {
				$thirdparties[] = $thirdparty;
			}
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting thirdparty list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving thirdparty list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeThirdpartyList($thirdparties),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/thirdparties'),
					$this->currentListParams(array('status', 'sortfield', 'sortorder', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one thirdparty with on demand embeds.
	 *
	 * @param int $id Thirdparty rowid
	 * @return array<string,mixed> Serialized thirdparty resource
	 *
	 * @url GET v1/thirdparties/{id}
	 *
	 * @throws RestException 400 Bad value for parameter include
	 * @throws RestException 403 Rights missing or access denied on the thirdparty
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 503 Database error when retrieving the contacts embed
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/thirdparties/{id}",
	 *     summary="Get one thirdparty with on demand embeds",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Thirdparty rowid", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: contacts", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized thirdparty", @OA\JsonContent(ref="#/components/schemas/Thirdparty")),
	 *     @OA\Response(response=400, description="Bad value for parameter include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied on the thirdparty", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the contacts embed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getThirdparty($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('societe', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}

		$include = RestplusListQuery::parseInclude(GETPOST('include', 'nohtml'), array('contacts'));

		$contacts = null;
		if (in_array('contacts', $include, true)) {
			$contacts = $this->fetchThirdpartyContacts((int) $thirdparty->id);
		}

		return $this->serializer->serializeThirdparty($thirdparty, $contacts);
	}

	/**
	 * Create an invoice with its lines in one call.
	 *
	 * Core drops nested lines and returns only the rowid, which forces N+1
	 * round trips and leaves partial invoices behind on failure. This endpoint
	 * validates strictly, collects every error, and creates header plus lines
	 * inside one database transaction. The core business methods do the work,
	 * so core triggers like BILL_CREATE fire normally.
	 *
	 * An Idempotency-Key header makes the create safe to retry. The key is
	 * claimed through a unique index before any work starts, so a concurrent
	 * retry reads as 409 and a reused key with another payload reads as 422.
	 * A replayed request returns the stored response with the header
	 * X-Restplus-Idempotent-Replay set to true.
	 *
	 * @param array $request_data Core header field names plus an optional lines array
	 * @return array<string,mixed> Full serialized invoice resource, money in integer minor units
	 *
	 * @url POST v1/invoices
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed, unknown field, or rejected line
	 * @throws RestException 401 Authentication required
	 * @throws RestException 403 Rights missing or thirdparty access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/invoices",
	 *     summary="Create an invoice with its lines in one call",
	 *     description="Atomic header plus lines inside one database transaction. Core triggers like BILL_CREATE fire normally. A failing line rolls back the whole invoice. Honors the Idempotency-Key header: a replayed request returns the stored response with X-Restplus-Idempotent-Replay set to true.",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", description="Makes the create safe to retry. Same key + same payload replays the stored response, same key + different payload answers 422, concurrent same key answers 409.", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/InvoiceInput")),
	 *     @OA\Response(response=201, description="Full serialized invoice, lines included", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=400, description="Validation failed, unknown field, or rejected line. Every validation error is collected in the errors detail array.", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=401, description="Authentication required", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or thirdparty access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postInvoice($request_data = null)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		$data = is_array($request_data) ? $request_data : array();

		// GETPOST reads request parameters only, so the header arrives through
		// $_SERVER like the core API reads DOLAPIKEY in api_access.
		$idempotencyKey = isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) ? trim((string) $_SERVER['HTTP_IDEMPOTENCY_KEY']) : '';

		$idempotency = null;
		$requestHash = '';
		$userId = (int) DolibarrApiAccess::$user->id;
		if ($idempotencyKey !== '') {
			$idempotency = new RestplusIdempotency($this->db);
			$requestHash = RestplusIdempotency::hashRequest($data);
			$decision = $idempotency->check($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_INVOICE, $userId, $requestHash);
			if ($decision['status'] === RestplusIdempotency::STATUS_MISMATCH) {
				throw new RestException(422, 'Idempotency key was already used with a different payload');
			}
			if ($decision['status'] === RestplusIdempotency::STATUS_CONCURRENT) {
				throw new RestException(409, 'Idempotency key is already being processed');
			}
			if ($decision['status'] === RestplusIdempotency::STATUS_REPLAY) {
				// The stored body is the exact resource the first request returned.
				header('X-Restplus-Idempotent-Replay: true');
				return json_decode((string) $decision['response_body'], true);
			}
		}

		try {
			$response = $this->createInvoice($data);
		} catch (\Throwable $e) {
			// A failed request releases the claim so a retry can run again.
			if ($idempotency !== null) {
				$idempotency->release($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_INVOICE, $userId, $requestHash);
			}
			throw $e;
		}

		if ($idempotency !== null) {
			// The store is best effort because the invoice already exists.
			// A store failure must not turn a created invoice into an error response.
			if ($idempotency->store($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_INVOICE, $userId, $requestHash, 201, (string) json_encode($response)) < 0) {
				// Without the stored body a retry re-executes the create instead of replaying.
				dol_syslog(__METHOD__.' Failed to store the idempotency response: '.$this->db->lasterror(), LOG_ERR);
			}
		}

		return $response;
	}

	/**
	 * Build and persist the invoice behind postInvoice.
	 *
	 * The idempotency wrapper owns the key lifecycle, so this method only
	 * validates and creates. Keeping the creation flow in its own method
	 * avoids wrapping every statement inside the retry handling.
	 *
	 * @param array<string,mixed> $data Boundary payload, already checked as an array
	 * @return array<string,mixed> Full serialized invoice resource
	 * @throws RestException When validation or creation fails
	 */
	private function createInvoice(array $data): array
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$input = new RestplusInvoiceInput();

		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			// One response lists every error so the consumer fixes the payload in a single iteration.
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}

		$socid = (int) $data['socid'];
		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch($socid) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.$socid.' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}

		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$invoice = new Facture($this->db);
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				// Trigger code filters on this mention to avoid sync loops, same as core create.
				$invoice->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue; // Already checked against the API user entity above.
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				// Core sanitization remains the reference for text fields.
				$value = $this->_checkValForAPI($field, $value, $invoice);
			}
			$invoice->$field = $value;
		}
		if (empty($data['date'])) {
			$invoice->date = dol_now();
		}

		// DoliDB counts nested begin() calls, so the core methods join this transaction
		// instead of committing early. Any failure below reaches our own rollback.
		$this->db->begin();

		$forceduedate = empty($data['date_lim_reglement']) ? 0 : (int) RestplusDateNormalizer::fromInput($data['date_lim_reglement']);
		$result = $invoice->create(DolibarrApiAccess::$user, 0, $forceduedate);
		if ($result < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error creating invoice', array_merge(array($invoice->error), $invoice->errors));
		}

		$lines = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : array();
		foreach ($lines as $index => $lineData) {
			$result = $this->addInvoiceLine($invoice, $input->normalizeLine($lineData));
			if ($result < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to insert line '.$index.'. '.$invoice->errorsToString());
			}
		}

		$this->db->commit();

		// Reload from the database so the response reflects what the lines actually computed.
		$invoice->fetch($invoice->id);
		$invoice->getLinesArray();

		return $this->serializer->serializeInvoice($invoice);
	}

	/**
	 * Add one validated line to a draft invoice.
	 *
	 * The argument order mirrors core postLine. The purchase price passes
	 * through explicitly because the core margin computation depends on global
	 * margin configuration, which would make the boundary unpredictable.
	 *
	 * @param Facture $invoice Draft invoice being built
	 * @param array<string,mixed> $line Normalized line values
	 * @return int Line id, or a negative value on failure
	 */
	private function addInvoiceLine(Facture $invoice, array $line): int
	{
		// Free text is sanitized before it reaches the database, like core postLine does.
		$desc = sanitizeVal(isset($line['desc']) ? (string) $line['desc'] : '', 'restricthtml');
		$label = sanitizeVal(isset($line['label']) ? (string) $line['label'] : '');
		$productType = isset($line['product_type']) ? (int) $line['product_type'] : 0;
		$fkParentLine = isset($line['fk_parent_line']) ? (int) $line['fk_parent_line'] : 0;
		if (($productType != 9 && empty($fkParentLine)) || $productType == 9) {
			$fkParentLine = 0; // Same reset as core postLine for child and title lines.
		}
		$subprice = isset($line['subprice']) ? $line['subprice'] : 0;

		$result = $invoice->addline(
			$desc,
			$subprice,
			isset($line['qty']) ? $line['qty'] : 0,
			isset($line['tva_tx']) ? $line['tva_tx'] : 0,
			isset($line['localtax1_tx']) ? $line['localtax1_tx'] : 0,
			isset($line['localtax2_tx']) ? $line['localtax2_tx'] : 0,
			isset($line['fk_product']) ? $line['fk_product'] : 0,
			isset($line['remise_percent']) ? $line['remise_percent'] : 0,
			isset($line['date_start']) ? $line['date_start'] : '',
			isset($line['date_end']) ? $line['date_end'] : '',
			isset($line['fk_code_ventilation']) ? $line['fk_code_ventilation'] : 0,
			isset($line['info_bits']) ? $line['info_bits'] : 0,
			isset($line['fk_remise_except']) ? $line['fk_remise_except'] : 0,
			isset($line['price_base_type']) ? $line['price_base_type'] : 'HT',
			$subprice, // Core postLine passes subprice as pu_ttc here too.
			$productType,
			isset($line['rang']) ? $line['rang'] : -1,
			isset($line['special_code']) ? $line['special_code'] : 0,
			isset($line['origin']) ? $line['origin'] : '',
			isset($line['origin_id']) ? $line['origin_id'] : 0,
			$fkParentLine,
			empty($line['fk_fournprice']) ? null : $line['fk_fournprice'],
			isset($line['pa_ht']) ? $line['pa_ht'] : 0,
			$label,
			isset($line['array_options']) ? $line['array_options'] : array(),
			isset($line['situation_percent']) ? $line['situation_percent'] : 100,
			isset($line['fk_prev_id']) ? $line['fk_prev_id'] : 0,
			isset($line['fk_unit']) ? $line['fk_unit'] : null,
			0,
			isset($line['ref_ext']) ? $line['ref_ext'] : ''
		);

		return $result;
	}

	/**
	 * Apply the lines include decision on one invoice.
	 *
	 * Facture::fetch loads the lines already, so an unrequested lines embed is
	 * dropped here instead of being sent.
	 *
	 * @param Facture           $invoice Invoice to complete
	 * @param array<int,string> $include Requested relationship names
	 * @return void
	 */
	private function applyInvoiceLinesInclude(Facture $invoice, array $include): void
	{
		if (in_array('lines', $include, true)) {
			// The guard covers versions where fetch would not load the lines.
			if (!isset($invoice->lines)) {
				$invoice->getLinesArray();
			}
		} else {
			unset($invoice->lines);
		}
	}

	/**
	 * Load thirdparties in one query, mapped by rowid.
	 *
	 * @param array<int,int> $socids Thirdparty rowids
	 * @return array<int,Societe> Map of socid to Societe instance
	 */
	private function fetchThirdpartiesBySocid(array $socids): array
	{
		$thirdparties = array();
		if (empty($socids)) {
			return $thirdparties;
		}

		$sql = 'SELECT rowid FROM '.$this->db->prefix().'societe';
		$sql .= ' WHERE rowid IN ('.implode(',', array_map('intval', $socids)).')';

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when fetching thirdparties: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving thirdparties');
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($obj->rowid) > 0) {
				$thirdparties[(int) $thirdparty->id] = $thirdparty;
			}
		}
		$this->db->free($resql);

		return $thirdparties;
	}

	/**
	 * Load the contacts of one thirdparty.
	 *
	 * @param int $socid Thirdparty rowid
	 * @return array<int,Contact> Contact instances ordered by rowid
	 */
	private function fetchThirdpartyContacts(int $socid): array
	{
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';

		$sql = 'SELECT rowid FROM '.$this->db->prefix().'socpeople';
		$sql .= ' WHERE fk_soc = '.((int) $socid);
		$sql .= ' AND entity IN ('.getEntity('socpeople').')';
		$sql .= $this->db->order('rowid', 'ASC');

		$contacts = array();
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when fetching contacts: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving contacts');
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$contact = new Contact($this->db);
			if ($contact->fetch($obj->rowid) > 0) {
				$contacts[] = $contact;
			}
		}
		$this->db->free($resql);

		return $contacts;
	}

	/**
	 * Absolute URL of a list endpoint, used as the base of paging links.
	 *
	 * dol_buildpath type 2 prefixes the main URL root with protocol and host,
	 * so the links resolve from any consumer location.
	 *
	 * @param string $route Route inside the restplus root, like v1/invoices
	 * @return string Absolute URL without query string
	 */
	private function listBaseUrl(string $route): string
	{
		return dol_buildpath('api/index.php/restplus/'.$route, 2);
	}

	/**
	 * Read the current list query parameters for the paging URLs.
	 *
	 * A paging link that dropped the active filters would silently widen the
	 * list, so every sent parameter is carried over. Only sent parameters are
	 * kept, to keep the URLs short.
	 *
	 * @param array<int,string> $names Parameter names to preserve
	 * @return array<string,string> Map of name to raw value
	 */
	private function currentListParams(array $names): array
	{
		$params = array();
		foreach ($names as $name) {
			$value = GETPOST($name, 'nohtml');
			if ($value !== '' && $value !== null && !is_array($value)) {
				$params[$name] = $value;
			}
		}
		return $params;
	}

	/**
	 * List recurring invoices with paging, filtering and sorting.
	 *
	 * The status names mirror the core template list: a draft has no
	 * frequency, a suspended template keeps one. Lines stay out of the list
	 * unless include=lines is requested, so a long list does not pay one
	 * line query per row. Rights mirror the core list, including the
	 * external user restriction and the sales representative perimeter.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/recurring-invoices
	 *
	 * @throws RestException 400 Bad value for parameter status, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/recurring-invoices",
	 *     summary="List recurring invoices with paging, filtering and sorting",
	 *     description="Lines stay out of the list unless include=lines is requested. Status names mirror the core template list: a draft has no frequency, a suspended template keeps one.",
	 *     @OA\Parameter(name="page", in="query", description="Page index, default 0", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", description="Page size, default 100, max 1000", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"draft","active","suspended"})),
	 *     @OA\Parameter(name="thirdparty_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","title","date_when","total_ttc"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Paged recurring invoice list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/RecurringInvoice")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter status, sortfield, sortorder or include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getRecurringInvoiceList()
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = GETPOST('status', 'nohtml');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = RestplusListQuery::normalizeSortfield(GETPOST('sortfield', 'nohtml'), self::RECURRING_INVOICE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder(GETPOST('sortorder', 'nohtml'));
		$include = RestplusListQuery::parseInclude(GETPOST('include', 'nohtml'), array('lines'));

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'facture_rec AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('invoice').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			// External users only see their own thirdparty, like the core list does.
			$sql .= ' AND t.fk_soc = '.((int) DolibarrApiAccess::$user->socid);
		} elseif ($thirdpartyId > 0) {
			$sql .= ' AND t.fk_soc = '.((int) $thirdpartyId);
		}
		if (!DolibarrApiAccess::$user->socid && !DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.fk_soc', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::recurringInvoiceStatusSql($status);

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving recurring invoice list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving recurring invoice list');
		}

		$withLines = in_array('lines', $include, true);
		$recurringInvoices = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rec = new FactureRec($this->db);
			if ($rec->fetch($obj->rowid, '', '', 0, $withLines ? 0 : 1) > 0) {
				$recurringInvoices[] = $rec;
			}
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting recurring invoice list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving recurring invoice list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeRecurringInvoiceList($recurringInvoices),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/recurring-invoices'),
					$this->currentListParams(array('status', 'thirdparty_id', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one recurring invoice with its lines.
	 *
	 * Lines travel with the resource by default here, because a template is
	 * mostly its lines and the ticket contract for this endpoint includes them.
	 *
	 * @param int $id Recurring invoice rowid
	 * @return array<string,mixed> Serialized recurring invoice resource
	 *
	 * @url GET v1/recurring-invoices/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied on the recurring invoice
	 * @throws RestException 404 Recurring invoice not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/recurring-invoices/{id}",
	 *     summary="Get one recurring invoice with its lines",
	 *     description="Lines travel with the resource by default here, because a template is mostly its lines.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Recurring invoice rowid", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized recurring invoice", @OA\JsonContent(ref="#/components/schemas/RecurringInvoice")),
	 *     @OA\Response(response=403, description="Rights missing or access denied on the recurring invoice", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Recurring invoice not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getRecurringInvoice($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';

		$rec = new FactureRec($this->db);
		// FactureRec::fetch answers a negative value when the row does not exist, not zero.
		if ($rec->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Recurring invoice with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $rec->socid)) {
			throw new RestException(403, 'Access not allowed on recurring invoice for login '.DolibarrApiAccess::$user->login);
		}

		return $this->serializer->serializeRecurringInvoice($rec);
	}

	/**
	 * Create a recurring invoice with its lines in one call.
	 *
	 * Core only creates a template from an existing invoice, so no core
	 * create-from-scratch contract exists. This endpoint validates strictly,
	 * collects every error, and creates header plus lines inside one database
	 * transaction. BILLREC_CREATE fires inside the transaction, so webhook
	 * events commit or roll back with the template.
	 *
	 * An Idempotency-Key header makes the create safe to retry, with the same
	 * replay, 422 and 409 semantics as the invoice create endpoint.
	 *
	 * @param array $request_data Boundary field names plus an optional lines array
	 * @return array<string,mixed> Full serialized recurring invoice resource, money in integer minor units
	 *
	 * @url POST v1/recurring-invoices
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed, unknown field, or rejected line
	 * @throws RestException 401 Authentication required
	 * @throws RestException 403 Rights missing or thirdparty access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/recurring-invoices",
	 *     summary="Create a recurring invoice with its lines in one call",
	 *     description="Core only creates a template from an existing invoice; this endpoint creates one from scratch, atomically. BILLREC_CREATE fires inside the transaction. Honors the Idempotency-Key header like the invoice create.",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", description="Makes the create safe to retry. Same key + same payload replays the stored response, same key + different payload answers 422, concurrent same key answers 409.", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/RecurringInvoiceInput")),
	 *     @OA\Response(response=201, description="Full serialized recurring invoice, lines included", @OA\JsonContent(ref="#/components/schemas/RecurringInvoice")),
	 *     @OA\Response(response=400, description="Validation failed, unknown field, or rejected line", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=401, description="Authentication required", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or thirdparty access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postRecurringInvoice($request_data = null)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		$data = is_array($request_data) ? $request_data : array();

		// GETPOST reads request parameters only, so the header arrives through
		// $_SERVER like the core API reads DOLAPIKEY in api_access.
		$idempotencyKey = isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) ? trim((string) $_SERVER['HTTP_IDEMPOTENCY_KEY']) : '';

		$idempotency = null;
		$requestHash = '';
		$userId = (int) DolibarrApiAccess::$user->id;
		if ($idempotencyKey !== '') {
			$idempotency = new RestplusIdempotency($this->db);
			$requestHash = RestplusIdempotency::hashRequest($data);
			$decision = $idempotency->check($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_RECURRING_INVOICE, $userId, $requestHash);
			if ($decision['status'] === RestplusIdempotency::STATUS_MISMATCH) {
				throw new RestException(422, 'Idempotency key was already used with a different payload');
			}
			if ($decision['status'] === RestplusIdempotency::STATUS_CONCURRENT) {
				throw new RestException(409, 'Idempotency key is already being processed');
			}
			if ($decision['status'] === RestplusIdempotency::STATUS_REPLAY) {
				// The stored body is the exact resource the first request returned.
				header('X-Restplus-Idempotent-Replay: true');
				return json_decode((string) $decision['response_body'], true);
			}
		}

		try {
			$response = $this->createRecurringInvoice($data);
		} catch (\Throwable $e) {
			// A failed request releases the claim so a retry can run again.
			if ($idempotency !== null) {
				$idempotency->release($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_RECURRING_INVOICE, $userId, $requestHash);
			}
			throw $e;
		}

		if ($idempotency !== null) {
			// The store is best effort because the recurring invoice already exists.
			// A store failure must not turn a created template into an error response.
			if ($idempotency->store($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_RECURRING_INVOICE, $userId, $requestHash, 201, (string) json_encode($response)) < 0) {
				// Without the stored body a retry re-executes the create instead of replaying.
				dol_syslog(__METHOD__.' Failed to store the idempotency response: '.$this->db->lasterror(), LOG_ERR);
			}
		}

		return $response;
	}

	/**
	 * Update a recurring invoice header and optionally replace its lines.
	 *
	 * Only the provided fields change, so a partial payload is a valid update.
	 * A provided lines array replaces the existing lines wholesale inside the
	 * same transaction. BILLREC_MODIFY fires once, after every change, so one
	 * update produces one webhook event.
	 *
	 * @param int $id Recurring invoice rowid
	 * @param array $request_data Boundary field names plus an optional lines array
	 * @return array<string,mixed> Full serialized recurring invoice resource
	 *
	 * @url PUT v1/recurring-invoices/{id}
	 *
	 * @throws RestException 400 Validation failed, unknown field, or rejected line
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Recurring invoice or thirdparty not found
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/recurring-invoices/{id}",
	 *     summary="Update a recurring invoice header and optionally replace its lines",
	 *     description="Only the provided fields change. A provided lines array replaces the existing lines wholesale inside the same transaction. BILLREC_MODIFY fires once after every change, so one update produces one webhook event.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Recurring invoice rowid", @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/RecurringInvoiceInput")),
	 *     @OA\Response(response=200, description="Full serialized recurring invoice", @OA\JsonContent(ref="#/components/schemas/RecurringInvoice")),
	 *     @OA\Response(response=400, description="Validation failed, unknown field, or rejected line", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Recurring invoice or thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putRecurringInvoice($id, $request_data = null)
	{
		global $conf;

		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$data = is_array($request_data) ? $request_data : array();

		$input = new RestplusRecurringInvoiceInput();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			// One response lists every error so the consumer fixes the payload in a single iteration.
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}

		$rec = new FactureRec($this->db);
		if ($rec->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Recurring invoice with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $rec->socid)) {
			throw new RestException(403, 'Access not allowed on recurring invoice for login '.DolibarrApiAccess::$user->login);
		}

		// A thirdparty change faces the same checks as a create.
		if (isset($data['socid']) && ((int) $data['socid']) !== ((int) $rec->socid)) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch((int) $data['socid']) <= 0) {
				throw new RestException(404, 'Thirdparty with id='.((int) $data['socid']).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
				throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
			}
		}

		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$header = $input->normalizeHeader($data);
		foreach ($header as $field => $value) {
			if ($field === 'caller' || $field === 'entity') {
				continue; // Handled below, like the core card does.
			}
			if ($input->headerType($field) === RestplusRecurringInvoiceInput::TYPE_STRING) {
				// Core sanitization remains the reference for text fields.
				// Without it a title or note stores raw HTML and executes on every render.
				$header[$field] = $this->_checkValForAPI($field, $value, $rec);
			}
		}
		if (isset($header['caller'])) {
			// Trigger code filters on this mention to avoid sync loops, same as core create.
			$rec->context['caller'] = sanitizeVal((string) $header['caller'], 'aZ09');
		}

		$this->db->begin();

		if ($this->updateRecurringInvoiceHeader($rec, $header) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating recurring invoice', array_merge(array($rec->error), $rec->errors));
		}

		if (array_key_exists('lines', $data) && is_array($data['lines'])) {
			if ($this->replaceRecurringInvoiceLines($rec, $data['lines'], $input) < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to replace lines. '.$rec->errorsToString());
			}
		}

		// Reload inside the transaction so the trigger and the response carry
		// the state the database actually holds, lines and totals included.
		$rec->fetch($rec->id);

		$result = $rec->call_trigger('BILLREC_MODIFY', DolibarrApiAccess::$user);
		if ($result < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating recurring invoice', array_merge(array($rec->error), $rec->errors));
		}

		$this->db->commit();

		return $this->serializer->serializeRecurringInvoice($rec);
	}

	/**
	 * Delete a recurring invoice.
	 *
	 * Core delete removes the lines, the header, the linked objects and the
	 * extrafields, and fires BILLREC_DELETE inside its own transaction, so
	 * the call is reused as is.
	 *
	 * @param int $id Recurring invoice rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/recurring-invoices/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Recurring invoice not found
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/recurring-invoices/{id}",
	 *     summary="Delete a recurring invoice with its lines",
	 *     description="Core FactureRec::delete is reused, so BILLREC_DELETE fires normally.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Recurring invoice rowid", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Recurring invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteRecurringInvoice($id)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('facture', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';

		$rec = new FactureRec($this->db);
		if ($rec->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Recurring invoice with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $rec->socid)) {
			throw new RestException(403, 'Access not allowed on recurring invoice for login '.DolibarrApiAccess::$user->login);
		}

		$result = $rec->delete(DolibarrApiAccess::$user);
		if ($result < 0) {
			throw new RestException(500, 'Error deleting recurring invoice', array_merge(array($rec->error), $rec->errors));
		}

		return array('id' => (int) $id, 'ref' => $rec->ref, 'deleted' => true);
	}

	/**
	 * Build and persist the recurring invoice behind postRecurringInvoice.
	 *
	 * Core FactureRec::create requires a source invoice and copies everything
	 * from it. Faking a source would burn a customer invoice number, and
	 * numbering gaps are a compliance problem in several countries. The header
	 * row is therefore inserted here with an explicit column list, while the
	 * stable public addline and call_trigger methods do the rest.
	 *
	 * @param array<string,mixed> $data Boundary payload, already checked as an array
	 * @return array<string,mixed> Full serialized recurring invoice resource
	 * @throws RestException When validation or creation fails
	 */
	private function createRecurringInvoice(array $data): array
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture-rec.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$input = new RestplusRecurringInvoiceInput();

		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			// One response lists every error so the consumer fixes the payload in a single iteration.
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}

		$socid = (int) $data['socid'];
		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch($socid) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.$socid.' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}

		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$header = $input->normalizeHeader($data);

		$rec = new FactureRec($this->db);
		foreach ($header as $field => $value) {
			if ($field === 'caller' || $field === 'entity') {
				continue; // Handled below, like the core card does.
			}
			if ($input->headerType($field) === RestplusRecurringInvoiceInput::TYPE_STRING) {
				// Core sanitization remains the reference for text fields.
				// Without it a title or note stores raw HTML and executes on every render.
				$header[$field] = $this->_checkValForAPI($field, $value, $rec);
			}
		}
		$rec->socid = $socid;
		$rec->title = isset($header['title']) ? (string) $header['title'] : '';
		$rec->titre = $rec->title; // Deprecated twin property, trigger consumers still read it.
		if (isset($header['caller'])) {
			$rec->context['caller'] = sanitizeVal((string) $header['caller'], 'aZ09');
		}

		// DoliDB counts nested begin() calls, so the core methods join this
		// transaction instead of committing early. Any failure below reaches
		// our own rollback.
		$this->db->begin();

		if ($this->insertRecurringInvoiceHeader($rec, $header) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error creating recurring invoice', array_merge(array($rec->error), $rec->errors));
		}

		// addline reads the thirdparty for the local tax computation.
		$rec->fetch_thirdparty();
		// addline reads these for the line multicurrency amounts. A template in
		// the default currency carries rate 1 and an empty code, like core
		// copies from a standard source invoice.
		$rec->multicurrency_tx = 1;
		$rec->multicurrency_code = '';

		$lines = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : array();
		foreach ($lines as $index => $lineData) {
			$result = $this->addRecurringInvoiceLine($rec, $input->normalizeLine($lineData));
			if ($result < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to insert line '.$index.'. '.$rec->errorsToString());
			}
		}

		$this->updateRecurringInvoiceAmount($rec);

		// Reload inside the transaction so the trigger and the response carry
		// the state the database actually holds, lines and totals included.
		$rec->fetch($rec->id);

		$result = $rec->call_trigger('BILLREC_CREATE', DolibarrApiAccess::$user);
		if ($result < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error creating recurring invoice', array_merge(array($rec->error), $rec->errors));
		}

		$this->db->commit();

		return $this->serializer->serializeRecurringInvoice($rec);
	}

	/**
	 * Insert the header row of a recurring invoice.
	 *
	 * The column list mirrors the core create insert, restricted to the fields
	 * the boundary accepts. Optional columns stay out when no value was
	 * provided, so the database defaults apply instead of an explicit null
	 * hitting a NOT NULL column. The cleaning defaults mirror the core create,
	 * so a template created here behaves like one created through the card.
	 *
	 * @param FactureRec $rec Recurring invoice being built, id set on success
	 * @param array<string,mixed> $header Normalized header values
	 * @return int The new rowid, or a negative value on failure
	 */
	private function insertRecurringInvoiceHeader(FactureRec $rec, array $header): int
	{
		global $conf;

		$columns = array('titre', 'fk_soc', 'entity', 'datec', 'fk_user_author', 'amount');
		$values = array(
			"'".$this->db->escape($rec->title)."'",
			(string) ((int) $rec->socid),
			(string) ((int) $conf->entity),
			"'".$this->db->idate(dol_now())."'",
			(string) ((int) DolibarrApiAccess::$user->id),
			'0',
		);

		// A template without frequency has no next generation date, like core create cleans it.
		$frequency = empty($header['frequency']) ? 0 : abs((int) $header['frequency']);
		$columns[] = 'frequency';
		$values[] = (string) $frequency;
		$columns[] = 'unit_frequency';
		$values[] = "'".$this->db->escape(isset($header['unit_frequency']) ? (string) $header['unit_frequency'] : '')."'";
		$columns[] = 'date_when';
		$values[] = ($frequency > 0 && !empty($header['date_when'])) ? "'".$this->db->idate((int) $header['date_when'])."'" : 'NULL';
		$columns[] = 'nb_gen_done';
		$values[] = '0';
		$columns[] = 'nb_gen_max';
		$values[] = (string) (empty($header['nb_gen_max']) ? 0 : (int) $header['nb_gen_max']);
		$columns[] = 'auto_validate';
		$values[] = (string) (empty($header['auto_validate']) ? 0 : (int) $header['auto_validate']);
		$columns[] = 'generate_pdf';
		$values[] = (string) (empty($header['generate_pdf']) ? 0 : (int) $header['generate_pdf']);
		$columns[] = 'suspended';
		$values[] = (string) (empty($header['suspended']) ? 0 : (int) $header['suspended']);
		$columns[] = 'usenewprice';
		$values[] = (string) (empty($header['usenewprice']) ? 0 : (int) $header['usenewprice']);
		// The column does not exist before Dolibarr 22.0, so old schemas skip it.
		if (RestplusCompat::factureRecSupportsColumn('rule_for_lines_dates')) {
			$columns[] = 'rule_for_lines_dates';
			$values[] = "'".$this->db->escape(empty($header['rule_for_lines_dates']) ? 'prepaid' : (string) $header['rule_for_lines_dates'])."'";
		}

		$optionalInts = array(
			'subtype' => 'subtype',
			'fk_projet' => 'fk_projet',
			'fk_account' => 'fk_account',
			'fk_cond_reglement' => 'fk_cond_reglement',
			'fk_mode_reglement' => 'fk_mode_reglement',
			'fk_societe_rib' => 'fk_societe_rib',
		);
		foreach ($optionalInts as $field => $column) {
			// A column unknown to the running schema stays out of the INSERT.
			if (!RestplusCompat::factureRecSupportsColumn($column)) {
				continue;
			}
			if (isset($header[$field]) && $header[$field] !== '') {
				$columns[] = $column;
				$values[] = (string) ((int) $header[$field]);
			}
		}

		$optionalStrings = array(
			'note_public' => 'note_public',
			'model_pdf' => 'modelpdf',
		);
		foreach ($optionalStrings as $field => $column) {
			if (isset($header[$field]) && $header[$field] !== '') {
				$columns[] = $column;
				$values[] = "'".$this->db->escape((string) $header[$field])."'";
			}
		}

		if (!empty($header['date_lim_reglement'])) {
			$columns[] = 'date_lim_reglement';
			$values[] = "'".dol_print_date((int) $header['date_lim_reglement'], 'day')."'";
		}

		$sql = 'INSERT INTO '.$this->db->prefix().'facture_rec ('.implode(', ', $columns).')';
		$sql .= ' VALUES ('.implode(', ', $values).')';

		$resql = $this->db->query($sql);
		if (!$resql) {
			$rec->error = $this->db->lasterror();
			return -1;
		}

		$rec->id = $this->db->last_insert_id($this->db->prefix().'facture_rec');

		return $rec->id;
	}

	/**
	 * Update the header row of a recurring invoice from the provided fields.
	 *
	 * Only the fields present in the normalized header are written, so a
	 * partial payload leaves every other column untouched.
	 *
	 * @param FactureRec $rec Recurring invoice being updated
	 * @param array<string,mixed> $header Normalized header values
	 * @return int 1 on success, a negative value on failure
	 */
	private function updateRecurringInvoiceHeader(FactureRec $rec, array $header): int
	{
		$sets = array();

		$intFields = array(
			'socid' => 'fk_soc',
			'frequency' => 'frequency',
			'nb_gen_max' => 'nb_gen_max',
			'auto_validate' => 'auto_validate',
			'generate_pdf' => 'generate_pdf',
			'suspended' => 'suspended',
			'usenewprice' => 'usenewprice',
			'subtype' => 'subtype',
			'fk_projet' => 'fk_projet',
			'fk_account' => 'fk_account',
			'fk_cond_reglement' => 'fk_cond_reglement',
			'fk_mode_reglement' => 'fk_mode_reglement',
			'fk_societe_rib' => 'fk_societe_rib',
		);
		foreach ($intFields as $field => $column) {
			// A column unknown to the running schema stays out of the UPDATE.
			if (!RestplusCompat::factureRecSupportsColumn($column)) {
				continue;
			}
			if (array_key_exists($field, $header)) {
				$sets[] = $column.' = '.((int) $header[$field]);
			}
		}

		$stringFields = array(
			'title' => 'titre',
			'unit_frequency' => 'unit_frequency',
			'note_public' => 'note_public',
			'model_pdf' => 'modelpdf',
			'rule_for_lines_dates' => 'rule_for_lines_dates',
		);
		foreach ($stringFields as $field => $column) {
			// A column unknown to the running schema stays out of the UPDATE.
			if (!RestplusCompat::factureRecSupportsColumn($column)) {
				continue;
			}
			if (array_key_exists($field, $header)) {
				$sets[] = $column." = '".$this->db->escape((string) $header[$field])."'";
			}
		}

		if (array_key_exists('date_when', $header)) {
			$sets[] = 'date_when = '.(!empty($header['date_when']) ? "'".$this->db->idate((int) $header['date_when'])."'" : 'NULL');
		}
		if (array_key_exists('date_lim_reglement', $header)) {
			$sets[] = 'date_lim_reglement = '.(!empty($header['date_lim_reglement']) ? "'".dol_print_date((int) $header['date_lim_reglement'], 'day')."'" : 'NULL');
		}

		// A template without frequency has no next generation date, like core create cleans it.
		if (array_key_exists('frequency', $header) && empty($header['frequency']) && !array_key_exists('date_when', $header)) {
			$sets[] = 'date_when = NULL';
		}

		if (empty($sets)) {
			return 1; // Nothing to write on the header.
		}

		$sql = 'UPDATE '.$this->db->prefix().'facture_rec SET '.implode(', ', $sets);
		$sql .= ' WHERE rowid = '.((int) $rec->id);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$rec->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Replace every line of a recurring invoice with the provided ones.
	 *
	 * Core FactureRec offers no line deletion method, so the delete mirrors
	 * the line cleanup of core FactureRec::delete, extrafields first. The
	 * totals are recomputed even when the provided array is empty, because
	 * addline is what usually triggers that recomputation.
	 *
	 * @param FactureRec $rec Recurring invoice being updated
	 * @param array<int,mixed> $lines Raw line payloads, already validated
	 * @param RestplusRecurringInvoiceInput $input Boundary normalizer
	 * @return int 1 on success, a negative value on failure
	 */
	private function replaceRecurringInvoiceLines(FactureRec $rec, array $lines, RestplusRecurringInvoiceInput $input): int
	{
		$sql = 'DELETE FROM '.$this->db->prefix().'facturedet_rec_extrafields';
		$sql .= ' WHERE fk_object IN (SELECT rowid FROM '.$this->db->prefix().'facturedet_rec WHERE fk_facture = '.((int) $rec->id).')';
		if (!$this->db->query($sql)) {
			$rec->error = $this->db->lasterror();
			return -1;
		}

		$sql = 'DELETE FROM '.$this->db->prefix().'facturedet_rec WHERE fk_facture = '.((int) $rec->id);
		if (!$this->db->query($sql)) {
			$rec->error = $this->db->lasterror();
			return -1;
		}

		// addline reads the code for the line multicurrency amounts. A fetched
		// template can carry a null code, which the escape would refuse.
		$rec->multicurrency_code = (string) $rec->multicurrency_code;

		foreach ($lines as $lineData) {
			if (!is_array($lineData)) {
				return -1; // Validated earlier, guard anyway.
			}
			$result = $this->addRecurringInvoiceLine($rec, $input->normalizeLine($lineData));
			if ($result < 0) {
				return $result;
			}
		}

		$rec->update_price(1);
		$this->updateRecurringInvoiceAmount($rec);

		return 1;
	}

	/**
	 * Store the computed total in the amount column.
	 *
	 * Core create fills this column from the source invoice total. Nothing in
	 * core reads it back, but parity keeps other modules un surprised.
	 *
	 * @param FactureRec $rec Recurring invoice whose totals are current
	 * @return void
	 */
	private function updateRecurringInvoiceAmount(FactureRec $rec): void
	{
		$sql = 'UPDATE '.$this->db->prefix().'facture_rec SET amount = '.((float) $rec->total_ttc);
		$sql .= ' WHERE rowid = '.((int) $rec->id);

		$this->db->query($sql);
	}

	/**
	 * Add one validated line to a recurring invoice.
	 *
	 * The argument order mirrors the core FactureRec::addline signature.
	 * date_start_fill and date_end_fill are flags on a template line, not
	 * dates, so they pass through as integers.
	 *
	 * @param FactureRec $rec Recurring invoice being built
	 * @param array<string,mixed> $line Normalized line values
	 * @return int Line id, or a negative value on failure
	 */
	private function addRecurringInvoiceLine(FactureRec $rec, array $line): int
	{
		// Free text is sanitized before it reaches the database, like core card-rec does.
		$desc = sanitizeVal(isset($line['desc']) ? (string) $line['desc'] : '', 'restricthtml');
		$label = sanitizeVal(isset($line['label']) ? (string) $line['label'] : '');
		$productType = isset($line['product_type']) ? (int) $line['product_type'] : 0;
		$fkParentLine = isset($line['fk_parent_line']) ? (int) $line['fk_parent_line'] : 0;
		if (($productType != 9 && empty($fkParentLine)) || $productType == 9) {
			$fkParentLine = 0; // Same reset as core for child and title lines.
		}
		$subprice = isset($line['subprice']) ? $line['subprice'] : 0;

		$result = $rec->addline(
			$desc,
			$subprice,
			isset($line['qty']) ? $line['qty'] : 0,
			isset($line['tva_tx']) ? $line['tva_tx'] : 0,
			isset($line['localtax1_tx']) ? $line['localtax1_tx'] : 0,
			isset($line['localtax2_tx']) ? $line['localtax2_tx'] : 0,
			isset($line['fk_product']) ? $line['fk_product'] : 0,
			isset($line['remise_percent']) ? $line['remise_percent'] : 0,
			isset($line['price_base_type']) ? $line['price_base_type'] : 'HT',
			isset($line['info_bits']) ? $line['info_bits'] : 0,
			0, // fk_remise_except has no column on a template line.
			$subprice, // Core passes subprice as pu_ttc here too.
			$productType,
			isset($line['rang']) ? $line['rang'] : -1,
			isset($line['special_code']) ? $line['special_code'] : 0,
			$label,
			isset($line['fk_unit']) ? $line['fk_unit'] : null,
			0, // pu_ht_devise, this boundary accepts no multicurrency input.
			isset($line['date_start_fill']) ? (int) $line['date_start_fill'] : 0,
			isset($line['date_end_fill']) ? (int) $line['date_end_fill'] : 0,
			empty($line['fk_fournprice']) ? null : $line['fk_fournprice'],
			isset($line['pa_ht']) ? $line['pa_ht'] : 0,
			$fkParentLine,
			isset($line['array_options']) ? $line['array_options'] : array()
		);

		return $result;
	}

	/**
	 * List orders with paging, filtering, sorting and on demand embeds.
	 *
	 * Rights mirror the core list: an external user only sees their own
	 * thirdparty, and an internal user without the client voir right only
	 * sees their own sales perimeter. A zero match list answers 200 with
	 * an empty data array, because a list endpoint reports a collection,
	 * not a missing resource.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/orders
	 *
	 * @throws RestException 400 Bad value for parameter status, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/orders",
	 *     summary="List orders with paging, filtering, sorting and on demand embeds",
	 *     description="A zero match list answers 200 with an empty data array. Lines stay out of the list unless include=lines is requested.",
	 *     @OA\Parameter(name="page", in="query", description="Page index, default 0", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", description="Page size, default 100, max 1000", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", description="Mapped on the core constants 0, 1, 3 and -1", @OA\Schema(type="string", enum={"draft","validated","closed","cancelled"})),
	 *     @OA\Parameter(name="thirdparty_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","ref","ref_client","date","total_ht","total_ttc"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Paged order list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Order")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter status, sortfield, sortorder or include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getOrderList()
	{
		if (!DolibarrApiAccess::$user->hasRight('commande', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = GETPOST('status', 'nohtml');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = RestplusListQuery::normalizeSortfield(GETPOST('sortfield', 'nohtml'), self::ORDER_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder(GETPOST('sortorder', 'nohtml'));
		$include = RestplusListQuery::parseInclude(GETPOST('include', 'nohtml'), array('lines', 'thirdparty'));

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'commande AS t';
		$sql .= ' INNER JOIN '.$this->db->prefix().'societe AS s ON (s.rowid = t.fk_soc)';
		$sql .= ' WHERE t.entity IN ('.getEntity('commande').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			// External users only see their own thirdparty, like the core list does.
			$sql .= ' AND t.fk_soc = '.((int) DolibarrApiAccess::$user->socid);
		} elseif ($thirdpartyId > 0) {
			$sql .= ' AND t.fk_soc = '.((int) $thirdpartyId);
		}
		if (!DolibarrApiAccess::$user->socid && !DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.fk_soc', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::orderStatusSql($status);

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving order list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving order list');
		}

		$orders = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$order = new Commande($this->db);
			if ($order->fetch($obj->rowid) > 0) {
				$this->applyOrderLinesInclude($order, $include);
				$orders[] = $order;
			}
		}
		$this->db->free($resql);

		// One query for every thirdparty of the page, instead of one per order.
		$thirdpartyBySocid = array();
		if (in_array('thirdparty', $include, true)) {
			$socids = array();
			foreach ($orders as $order) {
				$socids[(int) $order->socid] = (int) $order->socid;
			}
			$thirdpartyBySocid = $this->fetchThirdpartiesBySocid(array_values($socids));
		}

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting order list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving order list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeOrderList($orders, $thirdpartyBySocid),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/orders'),
					$this->currentListParams(array('status', 'thirdparty_id', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one order with on demand embeds.
	 *
	 * @param int $id Order rowid
	 * @return array<string,mixed> Serialized order resource
	 *
	 * @url GET v1/orders/{id}
	 *
	 * @throws RestException 400 Bad value for parameter include
	 * @throws RestException 403 Rights missing or access denied on the order
	 * @throws RestException 404 Order not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/orders/{id}",
	 *     summary="Get one order with on demand embeds",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Order rowid", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized order", @OA\JsonContent(ref="#/components/schemas/Order")),
	 *     @OA\Response(response=400, description="Bad value for parameter include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied on the order", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Order not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getOrder($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('commande', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$order = new Commande($this->db);
		if ($order->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Order with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('commande', $order->id)) {
			throw new RestException(403, 'Access not allowed on order for login '.DolibarrApiAccess::$user->login);
		}

		$include = RestplusListQuery::parseInclude(GETPOST('include', 'nohtml'), array('lines', 'thirdparty'));
		$this->applyOrderLinesInclude($order, $include);

		$thirdparty = null;
		if (in_array('thirdparty', $include, true) && $order->socid > 0) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($order->socid) <= 0) {
				$thirdparty = null;
			}
		}

		return $this->serializer->serializeOrder($order, $thirdparty);
	}

	/**
	 * Create an order with its lines in one call.
	 *
	 * Core POST /orders ignores the lines array and returns only the rowid,
	 * which forces N+1 round trips and leaves partial orders behind on
	 * failure. This endpoint validates strictly, collects every error, and
	 * creates header plus lines inside one database transaction. The core
	 * business methods do the work, so core triggers like ORDER_CREATE
	 * fire normally.
	 *
	 * An Idempotency-Key header makes the create safe to retry, with the
	 * same replay, 422 and 409 semantics as the invoice create endpoint.
	 *
	 * @param array $request_data Boundary field names plus an optional lines array
	 * @return array<string,mixed> Full serialized order resource, money in integer minor units
	 *
	 * @url POST v1/orders
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed, unknown field, or rejected line
	 * @throws RestException 401 Authentication required
	 * @throws RestException 403 Rights missing or thirdparty access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/orders",
	 *     summary="Create an order with its lines in one call",
	 *     description="Core POST /orders ignores the lines array and returns only the rowid. This endpoint creates header plus lines inside one transaction through the core Commande methods, so ORDER_CREATE fires normally and a failing line rolls back all. Honors the Idempotency-Key header like the invoice create.",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", description="Makes the create safe to retry. Same key + same payload replays the stored response, same key + different payload answers 422, concurrent same key answers 409.", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/OrderInput")),
	 *     @OA\Response(response=201, description="Full serialized order, lines included", @OA\JsonContent(ref="#/components/schemas/Order")),
	 *     @OA\Response(response=400, description="Validation failed, unknown field, or rejected line", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=401, description="Authentication required", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or thirdparty access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postOrder($request_data = null)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('commande', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		$data = is_array($request_data) ? $request_data : array();

		// GETPOST reads request parameters only, so the header arrives through
		// $_SERVER like the core API reads DOLAPIKEY in api_access.
		$idempotencyKey = isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) ? trim((string) $_SERVER['HTTP_IDEMPOTENCY_KEY']) : '';

		$idempotency = null;
		$requestHash = '';
		$userId = (int) DolibarrApiAccess::$user->id;
		if ($idempotencyKey !== '') {
			$idempotency = new RestplusIdempotency($this->db);
			$requestHash = RestplusIdempotency::hashRequest($data);
			$decision = $idempotency->check($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_ORDER, $userId, $requestHash);
			if ($decision['status'] === RestplusIdempotency::STATUS_MISMATCH) {
				throw new RestException(422, 'Idempotency key was already used with a different payload');
			}
			if ($decision['status'] === RestplusIdempotency::STATUS_CONCURRENT) {
				throw new RestException(409, 'Idempotency key is already being processed');
			}
			if ($decision['status'] === RestplusIdempotency::STATUS_REPLAY) {
				// The stored body is the exact resource the first request returned.
				header('X-Restplus-Idempotent-Replay: true');
				return json_decode((string) $decision['response_body'], true);
			}
		}

		try {
			$response = $this->createOrder($data);
		} catch (\Throwable $e) {
			// A failed request releases the claim so a retry can run again.
			if ($idempotency !== null) {
				$idempotency->release($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_ORDER, $userId, $requestHash);
			}
			throw $e;
		}

		if ($idempotency !== null) {
			// The store is best effort because the order already exists.
			// A store failure must not turn a created order into an error response.
			if ($idempotency->store($idempotencyKey, self::IDEMPOTENCY_ENDPOINT_ORDER, $userId, $requestHash, 201, (string) json_encode($response)) < 0) {
				// Without the stored body a retry re-executes the create instead of replaying.
				dol_syslog(__METHOD__.' Failed to store the idempotency response: '.$this->db->lasterror(), LOG_ERR);
			}
		}

		return $response;
	}

	/**
	 * Build and persist the order behind postOrder.
	 *
	 * The idempotency wrapper owns the key lifecycle, so this method only
	 * validates and creates. Keeping the creation flow in its own method
	 * avoids wrapping every statement inside the retry handling.
	 *
	 * @param array<string,mixed> $data Boundary payload, already checked as an array
	 * @return array<string,mixed> Full serialized order resource
	 * @throws RestException When validation or creation fails
	 */
	private function createOrder(array $data): array
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$input = new RestplusOrderInput();

		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			// One response lists every error so the consumer fixes the payload in a single iteration.
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}

		$socid = (int) $data['socid'];
		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch($socid) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.$socid.' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}

		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$order = new Commande($this->db);
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				// Trigger code filters on this mention to avoid sync loops, same as core create.
				$order->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue; // Already checked against the API user entity above.
			}
			if ($input->headerType($field) === RestplusOrderInput::TYPE_STRING) {
				// Core sanitization remains the reference for text fields.
				$value = $this->_checkValForAPI($field, $value, $order);
			}
			// The boundary names are the Commande property names, so no mapping table is needed.
			$order->$field = $value;
		}
		if (empty($data['date_commande'])) {
			$order->date_commande = dol_now();
		}

		// DoliDB counts nested begin() calls, so the core methods join this transaction
		// instead of committing early. Any failure below reaches our own rollback.
		$this->db->begin();

		$result = $order->create(DolibarrApiAccess::$user);
		if ($result < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error creating order', array_merge(array($order->error), $order->errors));
		}

		$lines = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : array();
		foreach ($lines as $index => $lineData) {
			$result = $this->addOrderLine($order, $input->normalizeLine($lineData));
			if ($result < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to insert line '.$index.'. '.$order->errorsToString());
			}
		}

		$this->db->commit();

		// Reload from the database so the response reflects what the lines actually computed.
		$order->fetch($order->id);

		return $this->serializer->serializeOrder($order);
	}

	/**
	 * Add one validated line to a draft order.
	 *
	 * The argument order mirrors the core Commande::addline signature, which
	 * differs from the invoice one: info_bits and fk_remise_except sit before
	 * price_base_type, and the dates sit after pu_ttc.
	 *
	 * @param Commande $order Draft order being built
	 * @param array<string,mixed> $line Normalized line values
	 * @return int Line id, or a negative value on failure
	 */
	private function addOrderLine(Commande $order, array $line): int
	{
		// Free text is sanitized before it reaches the database, like core postLine does.
		$desc = sanitizeVal(isset($line['desc']) ? (string) $line['desc'] : '', 'restricthtml');
		$label = sanitizeVal(isset($line['label']) ? (string) $line['label'] : '');
		$productType = isset($line['product_type']) ? (int) $line['product_type'] : 0;
		$fkParentLine = isset($line['fk_parent_line']) ? (int) $line['fk_parent_line'] : 0;
		if (($productType != 9 && empty($fkParentLine)) || $productType == 9) {
			$fkParentLine = 0; // Same reset as core postLine for child and title lines.
		}
		$subprice = isset($line['subprice']) ? $line['subprice'] : 0;

		$result = $order->addline(
			$desc,
			$subprice,
			isset($line['qty']) ? $line['qty'] : 0,
			isset($line['tva_tx']) ? $line['tva_tx'] : 0,
			isset($line['localtax1_tx']) ? $line['localtax1_tx'] : 0,
			isset($line['localtax2_tx']) ? $line['localtax2_tx'] : 0,
			isset($line['fk_product']) ? $line['fk_product'] : 0,
			isset($line['remise_percent']) ? $line['remise_percent'] : 0,
			isset($line['info_bits']) ? $line['info_bits'] : 0,
			isset($line['fk_remise_except']) ? $line['fk_remise_except'] : 0,
			isset($line['price_base_type']) ? $line['price_base_type'] : 'HT',
			$subprice, // Core postLine passes subprice as pu_ttc here too.
			isset($line['date_start']) ? $line['date_start'] : '',
			isset($line['date_end']) ? $line['date_end'] : '',
			$productType,
			isset($line['rang']) ? $line['rang'] : -1,
			isset($line['special_code']) ? $line['special_code'] : 0,
			$fkParentLine,
			empty($line['fk_fournprice']) ? null : $line['fk_fournprice'],
			isset($line['pa_ht']) ? $line['pa_ht'] : 0,
			$label,
			isset($line['array_options']) ? $line['array_options'] : array(),
			isset($line['fk_unit']) ? $line['fk_unit'] : null,
			isset($line['origin']) ? $line['origin'] : '',
			isset($line['origin_id']) ? $line['origin_id'] : 0,
			0, // pu_ht_devise, this boundary accepts no multicurrency input.
			isset($line['ref_ext']) ? $line['ref_ext'] : '',
			0,
			''
		);

		return $result;
	}

	/**
	 * Update an order header and optionally replace its lines.
	 *
	 * Only the provided fields change, so a partial payload is a valid update.
	 * A provided lines array replaces the existing lines wholesale inside the
	 * same transaction. Core update and the line methods fire ORDER_MODIFY
	 * each, so the trigger is suppressed here and fired once at the end:
	 * one update produces one webhook event.
	 *
	 * @param int $id Order rowid
	 * @param array $request_data Boundary field names plus an optional lines array
	 * @return array<string,mixed> Full serialized order resource
	 *
	 * @url PUT v1/orders/{id}
	 *
	 * @throws RestException 400 Validation failed, unknown field, or rejected line
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Order or thirdparty not found
	 * @throws RestException 409 Order is not a draft
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/orders/{id}",
	 *     summary="Update an order header and optionally replace its lines",
	 *     description="Only the provided fields change. A provided lines array replaces the existing lines wholesale inside the same transaction (draft orders only, like the core card). ORDER_MODIFY fires once after every change, so one update produces one webhook event.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Order rowid", @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/OrderInput")),
	 *     @OA\Response(response=200, description="Full serialized order", @OA\JsonContent(ref="#/components/schemas/Order")),
	 *     @OA\Response(response=400, description="Validation failed, unknown field, or rejected line", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Order or thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Order is not a draft", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putOrder($id, $request_data = null)
	{
		global $conf;

		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('commande', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$data = is_array($request_data) ? $request_data : array();

		$input = new RestplusOrderInput();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			// One response lists every error so the consumer fixes the payload in a single iteration.
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}

		$order = new Commande($this->db);
		if ($order->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Order with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('commande', $order->id)) {
			throw new RestException(403, 'Access not allowed on order for login '.DolibarrApiAccess::$user->login);
		}

		if ((int) $order->status !== Commande::STATUS_DRAFT) {
			// The core card edits draft orders only. A validated order already
			// feeds the accounting chain, so the refusal happens here.
			throw new RestException(409, 'Only a draft order can be updated');
		}

		// A thirdparty change faces the same checks as a create.
		if (isset($data['socid']) && ((int) $data['socid']) !== ((int) $order->socid)) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch((int) $data['socid']) <= 0) {
				throw new RestException(404, 'Thirdparty with id='.((int) $data['socid']).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
				throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
			}
		}

		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$header = $input->normalizeHeader($data);
		foreach ($header as $field => $value) {
			if ($field === 'caller') {
				// Trigger code filters on this mention to avoid sync loops, same as core create.
				$order->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue; // Already checked against the API user entity above.
			}
			if ($input->headerType($field) === RestplusOrderInput::TYPE_STRING) {
				// Core sanitization remains the reference for text fields.
				$value = $this->_checkValForAPI($field, $value, $order);
			}
			$order->$field = $value;
		}

		$this->db->begin();

		// The trigger is suppressed because it fires once more below, after
		// the line replacement, so one PUT produces one ORDER_MODIFY event.
		if ($order->update(DolibarrApiAccess::$user, 1) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating order', array_merge(array($order->error), $order->errors));
		}

		// Core update writes no column for these boundary fields, so they are
		// written here. Accepting a field and dropping it silently is the core
		// bug this module exists to remove.
		if ($this->updateOrderExtraColumns($order, $header) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating order', array_merge(array($order->error), $order->errors));
		}

		if (array_key_exists('lines', $data) && is_array($data['lines'])) {
			if ($this->replaceOrderLines($order, $data['lines'], $input) < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to replace lines. '.$order->errorsToString());
			}
		}

		// Reload inside the transaction so the trigger and the response carry
		// the state the database actually holds, lines and totals included.
		$order->fetch($order->id);

		$result = $order->call_trigger('ORDER_MODIFY', DolibarrApiAccess::$user);
		if ($result < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating order', array_merge(array($order->error), $order->errors));
		}

		$this->db->commit();

		return $this->serializer->serializeOrder($order);
	}

	/**
	 * Write the boundary columns that core Commande::update leaves out.
	 *
	 * Only the provided fields are written, so a partial payload leaves every
	 * other column untouched.
	 *
	 * @param Commande $order Order being updated
	 * @param array<string,mixed> $header Normalized header values
	 * @return int 1 on success, a negative value on failure
	 */
	private function updateOrderExtraColumns(Commande $order, array $header): int
	{
		$sets = array();

		$intFields = array(
			'availability_id' => 'fk_availability',
			'fk_delivery_address' => 'fk_delivery_address',
			'fk_incoterms' => 'fk_incoterms',
			'source' => 'source',
		);
		foreach ($intFields as $field => $column) {
			if (array_key_exists($field, $header)) {
				$sets[] = $column.' = '.((int) $header[$field]);
			}
		}

		if (array_key_exists('location_incoterms', $header)) {
			$sets[] = "location_incoterms = '".$this->db->escape((string) $header['location_incoterms'])."'";
		}
		if (array_key_exists('multicurrency_code', $header)) {
			$sets[] = "multicurrency_code = '".$this->db->escape((string) $header['multicurrency_code'])."'";
		}
		if (array_key_exists('multicurrency_tx', $header)) {
			$sets[] = 'multicurrency_tx = '.((float) $header['multicurrency_tx']);
		}

		if (empty($sets)) {
			return 1; // Nothing to write outside the core update.
		}

		$sql = 'UPDATE '.$this->db->prefix().'commande SET '.implode(', ', $sets);
		$sql .= ' WHERE rowid = '.((int) $order->id);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$order->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Replace every line of an order with the provided ones.
	 *
	 * Core deleteLine and addline only run on a draft order, so a line
	 * replacement on a validated order fails here like it does on the card.
	 * Each core call joins the surrounding transaction, so a rejected line
	 * rolls the whole update back.
	 *
	 * @param Commande $order Order being updated
	 * @param array<int,mixed> $lines Raw line payloads, already validated
	 * @param RestplusOrderInput $input Boundary normalizer
	 * @return int 1 on success, a negative value on failure
	 */
	private function replaceOrderLines(Commande $order, array $lines, RestplusOrderInput $input): int
	{
		foreach ($order->lines as $line) {
			$result = $order->deleteLine(DolibarrApiAccess::$user, (int) $line->id);
			if ($result < 0) {
				return $result;
			}
		}

		foreach ($lines as $lineData) {
			if (!is_array($lineData)) {
				return -1; // Validated earlier, guard anyway.
			}
			$result = $this->addOrderLine($order, $input->normalizeLine($lineData));
			if ($result < 0) {
				return $result;
			}
		}

		return 1;
	}

	/**
	 * Delete an order.
	 *
	 * Core delete removes the lines, the header, the linked objects and the
	 * extrafields, and fires ORDER_DELETE inside its own transaction, so the
	 * call is reused as is.
	 *
	 * @param int $id Order rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/orders/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Order not found
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/orders/{id}",
	 *     summary="Delete an order with its lines",
	 *     description="Core Commande::delete is reused, so ORDER_DELETE fires normally.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Order rowid", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Order not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteOrder($id)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('commande', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';

		$order = new Commande($this->db);
		if ($order->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Order with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('commande', $order->id)) {
			throw new RestException(403, 'Access not allowed on order for login '.DolibarrApiAccess::$user->login);
		}

		$result = $order->delete(DolibarrApiAccess::$user);
		if ($result < 0) {
			throw new RestException(500, 'Error deleting order', array_merge(array($order->error), $order->errors));
		}

		return array('id' => (int) $id, 'ref' => $order->ref, 'deleted' => true);
	}

	/**
	 * Validate an order.
	 *
	 * The core valid method fires ORDER_VALIDATE inside its own transaction
	 * and renumbers a provisional ref, so the call is reused as is. Validating
	 * an already validated order answers the current resource, which makes
	 * the endpoint safe to retry.
	 *
	 * @param int $id Order rowid
	 * @return array<string,mixed> Full serialized order resource
	 *
	 * @url POST v1/orders/{id}/validate
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Order not found
	 * @throws RestException 400 Validation refused by the business rules
	 * @throws RestException 500 Validation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/orders/{id}/validate",
	 *     summary="Validate an order",
	 *     description="Core Commande::valid fires ORDER_VALIDATE and renumbers a provisional ref. Validating an already validated order answers the current resource, so the call is safe to retry.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Order rowid", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Full serialized order", @OA\JsonContent(ref="#/components/schemas/Order")),
	 *     @OA\Response(response=400, description="Validation refused by the business rules", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Order not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postOrderValidate($id)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('commande', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';

		$order = new Commande($this->db);
		if ($order->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Order with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('commande', $order->id)) {
			throw new RestException(403, 'Access not allowed on order for login '.DolibarrApiAccess::$user->login);
		}

		$result = $order->valid(DolibarrApiAccess::$user);
		if ($result < 0) {
			if ($order->error === 'NotEnoughPermissions') {
				// The permission check inside valid can fail where the endpoint
				// check passed, for example with advanced perms. That is a 403.
				throw new RestException(403, 'Permission denied to validate this order');
			}
			throw new RestException(400, 'Error validating order. '.$order->errorsToString());
		}

		// Reload so the response carries the definitive ref and status.
		$order->fetch($order->id);

		return $this->serializer->serializeOrder($order);
	}

	/**
	 * Close an order.
	 *
	 * The core cloture method fires ORDER_CLOSE inside its own transaction,
	 * so the call is reused as is. Closing an already closed order answers
	 * the current resource, which makes the endpoint safe to retry.
	 * A draft or cancelled order is refused, because the core update would
	 * match no row yet still fire the trigger.
	 *
	 * @param int $id Order rowid
	 * @return array<string,mixed> Full serialized order resource
	 *
	 * @url POST v1/orders/{id}/close
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Order not found
	 * @throws RestException 409 Order is a draft or cancelled
	 * @throws RestException 500 Closure failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/orders/{id}/close",
	 *     summary="Close an order",
	 *     description="Core Commande::cloture fires ORDER_CLOSE. Closing an already closed order answers the current resource, so the call is safe to retry. A draft or cancelled order is refused with 409 because the core update would match no row yet still fire the trigger.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Order rowid", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Full serialized order", @OA\JsonContent(ref="#/components/schemas/Order")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Order not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Order is a draft or cancelled", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Closure failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postOrderClose($id)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('commande', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';

		$order = new Commande($this->db);
		if ($order->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Order with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('commande', $order->id)) {
			throw new RestException(403, 'Access not allowed on order for login '.DolibarrApiAccess::$user->login);
		}

		if ((int) $order->status <= Commande::STATUS_DRAFT) {
			// Core cloture updates only rows with fk_statut above draft. On a
			// draft or cancelled order the update matches nothing yet the
			// ORDER_CLOSE trigger still fires, so the refusal happens here.
			throw new RestException(409, 'Only a validated order can be closed');
		}

		$result = $order->cloture(DolibarrApiAccess::$user);
		if ($result < 0) {
			throw new RestException(500, 'Error closing order', array_merge(array($order->error), $order->errors));
		}

		// Reload so the response carries the closure status and date.
		$order->fetch($order->id);

		// cloture answers 0 both when the order was already closed and when
		// the permission check inside it failed. Only the first case is a
		// successful retry, so the status decides which answer is honest.
		if ($result === 0 && (int) $order->status !== Commande::STATUS_CLOSED) {
			throw new RestException(403, 'Permission denied to close this order');
		}

		return $this->serializer->serializeOrder($order);
	}

	/**
	 * Apply the lines include decision on one order.
	 *
	 * Commande::fetch loads the lines unconditionally, so an unrequested
	 * lines embed is dropped here instead of being sent.
	 *
	 * @param Commande          $order Order to complete
	 * @param array<int,string> $include Requested relationship names
	 * @return void
	 */
	private function applyOrderLinesInclude(Commande $order, array $include): void
	{
		if (in_array('lines', $include, true)) {
			// The guard covers versions where fetch would not load the lines.
			if (!isset($order->lines)) {
				$order->getLinesArray();
			}
		} else {
			unset($order->lines);
		}
	}

	/**
	 * Enforce the per user token bucket on a write endpoint.
	 *
	 * Read endpoints stay unlimited because they carry a lower abuse risk.
	 * The limit headers go out on every write response, the Retry-After
	 * header only when the bucket refused the request.
	 *
	 * @return void
	 * @throws RestException 429 When the bucket is empty
	 */
	private function checkRateLimit(): void
	{
		$rateLimit = new RestplusRateLimit($this->db);
		$decision = $rateLimit->check($this->rateLimitKey());

		header('X-RateLimit-Limit: '.((int) $decision['limit']));
		header('X-RateLimit-Remaining: '.((int) $decision['remaining']));
		if (!$decision['allowed']) {
			header('Retry-After: '.((int) $decision['retry_after']));
			throw new RestException(429, 'Rate limit exceeded, retry later');
		}
	}

	/**
	 * Resolve the bucket identity of the calling client.
	 *
	 * The bucket follows the authenticated user, never a request parameter.
	 * A key read from the request body could differ from the one that
	 * authenticated the call, which would hand every request a fresh bucket.
	 *
	 * @return string Bucket identity, hashed before it reaches the table
	 */
	private function rateLimitKey(): string
	{
		return 'user#'.((int) DolibarrApiAccess::$user->id);
	}
}
