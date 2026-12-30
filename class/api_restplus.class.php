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
require_once __DIR__.'/paymentallocations.class.php';
require_once __DIR__.'/invoiceinput.class.php';
require_once __DIR__.'/recurringinvoiceinput.class.php';
require_once __DIR__.'/orderinput.class.php';
require_once __DIR__.'/documentdownload.class.php';
require_once __DIR__.'/creditnote.class.php';
require_once __DIR__.'/invoicedelete.class.php';
require_once __DIR__.'/idempotency.class.php';
require_once __DIR__.'/ratelimit.class.php';
require_once __DIR__.'/listquery.class.php';
require_once __DIR__.'/compat.class.php';
require_once __DIR__.'/resourceinput.class.php';
require_once __DIR__.'/receiptstore.class.php';
require_once __DIR__.'/webhookenqueue.class.php';
require_once __DIR__.'/accounting.class.php';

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
 *     description="Serialized invoice. Money fields are integer minor units, dates ISO 8601 UTC. lines, thirdparty, payments and creditnotes appear only when requested or when the endpoint returns them nested.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="ref_client", type="string"),
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="statut", type="integer"),
 *     @OA\Property(property="status", type="integer", description="Numeric status twin of statut: 0 draft, 1 validated, 2 paid, 3 cancelled"),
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
 *     @OA\Property(property="last_main_doc", type="string", description="Relative path of the last main generated document, loaded by Facture::fetch from the persisted column. Empty when no document was ever generated. Read-only, never triggers generation."),
 *     @OA\Property(property="multicurrency_code", type="string"),
 *     @OA\Property(property="multicurrency_tx", type="number", format="float"),
 *     @OA\Property(property="multicurrency_total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="multicurrency_total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="multicurrency_total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="import_key", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/InvoiceLine")),
 *     @OA\Property(property="thirdparty", ref="#/components/schemas/Thirdparty"),
 *     @OA\Property(property="payments", type="array", description="Embedded on the invoice single read with include=payments", @OA\Items(ref="#/components/schemas/Payment")),
 *     @OA\Property(property="creditnotes", type="array", description="Credit notes linked to this invoice, embedded on the single read with include=creditnotes", @OA\Items(ref="#/components/schemas/Invoice"))
 * )
 * @OA\Schema(
 *     schema="Thirdparty",
 *     description="Serialized thirdparty. contacts appears only on the single read with include=contacts. Both vocabulary twins are exposed like the core API does: nom and name, country_id and country_code. The creation timestamp travels as date_creation, the property core actually sets.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="nom", type="string"),
 *     @OA\Property(property="name", type="string", description="Core-compatible twin of nom"),
 *     @OA\Property(property="name_alias", type="string"),
 *     @OA\Property(property="email", type="string"),
 *     @OA\Property(property="phone", type="string"),
 *     @OA\Property(property="address", type="string"),
 *     @OA\Property(property="zip", type="string"),
 *     @OA\Property(property="town", type="string"),
 *     @OA\Property(property="country_id", type="integer"),
 *     @OA\Property(property="country_code", type="string", description="Core-compatible twin of country_id"),
 *     @OA\Property(property="tva_intra", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="client", type="integer"),
 *     @OA\Property(property="fournisseur", type="integer"),
 *     @OA\Property(property="code_client", type="string"),
 *     @OA\Property(property="datec", type="string", format="date-time"),
 *     @OA\Property(property="date_creation", type="string", format="date-time", description="Creation timestamp, the property core sets on Societe"),
 *     @OA\Property(property="contacts", type="array", @OA\Items(ref="#/components/schemas/Contact"))
 * )
 * @OA\Schema(
 *     schema="Contact",
 *     description="Serialized contact. Also embedded on the thirdparty single read with include=contacts.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="lastname", type="string"),
 *     @OA\Property(property="firstname", type="string"),
 *     @OA\Property(property="email", type="string"),
 *     @OA\Property(property="phone_pro", type="string"),
 *     @OA\Property(property="phone_perso", type="string"),
 *     @OA\Property(property="phone_mobile", type="string"),
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="ref_ext", type="string"),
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
 *     @OA\Property(property="type", type="string", example="invoice.created", description="One of the module trigger-derived event types, or ping"),
 *     @OA\Property(property="created", type="string", format="date-time"),
 *     @OA\Property(property="data", type="object",
 *         @OA\Property(property="object", type="object", description="Serialized resource, same shape as the REST response schemas")
 *     )
 * )
 * @OA\Schema(
 *     schema="ProposalLine",
 *     description="Serialized proposal line. Money fields are integer minor units.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="fk_propal", type="integer"),
 *     @OA\Property(property="fk_product", type="integer"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="desc", type="string"),
 *     @OA\Property(property="product_type", type="integer"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="subprice", type="integer", description="Minor units"),
 *     @OA\Property(property="remise_percent", type="number", format="float"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="rang", type="integer")
 * )
 * @OA\Schema(
 *     schema="Proposal",
 *     description="Serialized proposal. Money fields are integer minor units, dates ISO 8601 UTC.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="ref_client", type="string"),
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="statut", type="integer"),
 *     @OA\Property(property="status", type="integer"),
 *     @OA\Property(property="date", type="string", format="date-time"),
 *     @OA\Property(property="fin_validite", type="string", format="date-time"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/ProposalLine")),
 *     @OA\Property(property="thirdparty", ref="#/components/schemas/Thirdparty")
 * )
 * @OA\Schema(
 *     schema="ProposalInput",
 *     description="Proposal create or update input. Unknown fields are rejected with 400.",
 *     required={"socid"},
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="date", type="string"),
 *     @OA\Property(property="ref_client", type="string"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/ProposalLine"))
 * )
 * @OA\Schema(
 *     schema="Payment",
 *     description="Serialized payment. Money fields are integer minor units, except multicurrency_amount which is a major-unit decimal string (ADR 0012).",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="datepaye", type="string", format="date-time"),
 *     @OA\Property(property="amount", type="integer", description="Minor units"),
 *     @OA\Property(property="multicurrency_amount", type="string", description="Major-unit decimal string with up to 8 fractional digits (column double(24,8), keeps KWD/CLF/BTC precision). BREAKING in 2.0.0: was integer minor units, see CHANGELOG and ADR 0012"),
 *     @OA\Property(property="num_payment", type="string"),
 *     @OA\Property(property="statut", type="integer", description="Dolibarr payment status: 0 to validate, 1 validated, 2 rejected"),
 *     @OA\Property(property="status", type="integer", description="Numeric status twin of statut"),
 *     @OA\Property(property="type_code", type="string"),
 *     @OA\Property(property="allocations", type="array", description="Per-invoice shares of the payment total, each amount in integer minor units", @OA\Items(ref="#/components/schemas/PaymentAllocation")),
 *     @OA\Property(property="invoice", ref="#/components/schemas/Invoice"),
 *     @OA\Property(property="thirdparty", ref="#/components/schemas/Thirdparty")
 * )
 * @OA\Schema(
 *     schema="PaymentAllocation",
 *     description="Share of a payment allocated to one invoice, read from the payment-invoice allocation table. amount is in integer minor units",
 *     @OA\Property(property="invoice_id", type="integer"),
 *     @OA\Property(property="amount", type="integer", description="Minor units")
 * )
 * @OA\Schema(
 *     schema="PaymentInput",
 *     description="Payment create input. Amount is in integer minor units.",
 *     required={"invoice_id","amount","payment_mode_id"},
 *     @OA\Property(property="invoice_id", type="integer"),
 *     @OA\Property(property="amount", type="integer", description="Minor units"),
 *     @OA\Property(property="date", type="string"),
 *     @OA\Property(property="payment_mode_id", type="integer"),
 *     @OA\Property(property="account_id", type="integer"),
 *     @OA\Property(property="num_payment", type="string"),
 *     @OA\Property(property="note_private", type="string"),
 *     @OA\Property(property="close_paid_invoices", type="integer")
 * )
 * @OA\Schema(
 *     schema="PaymentUpdateInput",
 *     description="Payment update input.",
 *     @OA\Property(property="date", type="string"),
 *     @OA\Property(property="num_payment", type="string"),
 *     @OA\Property(property="account_id", type="integer"),
 *     @OA\Property(property="note_private", type="string")
 * )
 * @OA\Schema(
 *     schema="Product",
 *     description="Serialized product. Money fields are integer minor units.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="description", type="string"),
 *     @OA\Property(property="type", type="integer"),
 *     @OA\Property(property="price", type="integer", description="Minor units"),
 *     @OA\Property(property="price_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="status", type="integer"),
 *     @OA\Property(property="stock_reel", type="number", format="float"),
 *     @OA\Property(property="categories", type="array", @OA\Items(type="object")),
 *     @OA\Property(property="stock", type="object")
 * )
 * @OA\Schema(
 *     schema="ProductInput",
 *     description="Product create or update input. Money fields are integer minor units. Unknown fields are rejected with 400.",
 *     required={"ref"},
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="description", type="string"),
 *     @OA\Property(property="type", type="integer"),
 *     @OA\Property(property="price", type="integer", description="Minor units"),
 *     @OA\Property(property="price_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="tva_tx", type="number", format="float"),
 *     @OA\Property(property="status", type="integer")
 * )
 * @OA\Schema(
 *     schema="ThirdpartyInput",
 *     description="Thirdparty create or update input. Unknown fields are rejected with 400. nom also accepts the core-compatible alias name. country_code is resolved to country_id when country_id is absent, like the core API does.",
 *     required={"nom"},
 *     @OA\Property(property="nom", type="string", description="Mandatory on create. The core-compatible alias name is accepted instead."),
 *     @OA\Property(property="name", type="string", description="Core-compatible alias of nom"),
 *     @OA\Property(property="name_alias", type="string"),
 *     @OA\Property(property="email", type="string"),
 *     @OA\Property(property="phone", type="string"),
 *     @OA\Property(property="client", type="integer"),
 *     @OA\Property(property="fournisseur", type="integer"),
 *     @OA\Property(property="address", type="string"),
 *     @OA\Property(property="zip", type="string"),
 *     @OA\Property(property="town", type="string"),
 *     @OA\Property(property="country_id", type="integer"),
 *     @OA\Property(property="country_code", type="string", description="Resolved to country_id when country_id is absent"),
 *     @OA\Property(property="tva_intra", type="string"),
 *     @OA\Property(property="ref_ext", type="string"),
 *     @OA\Property(property="code_client", type="string")
 * )
 * @OA\Schema(
 *     schema="ThirdpartyStats",
 *     description="Thirdparty billing statistics. Money fields are integer minor units.",
 *     @OA\Property(property="thirdparty_id", type="integer"),
 *     @OA\Property(property="revenue", type="integer", description="Minor units"),
 *     @OA\Property(property="outstanding", type="integer", description="Minor units"),
 *     @OA\Property(property="invoice_count", type="integer")
 * )
 * @OA\Schema(
 *     schema="ContactInput",
 *     description="Contact create or update input. Unknown fields are rejected with 400. Any supplied socid is validated against the thirdparties visible to the caller.",
 *     required={"lastname"},
 *     @OA\Property(property="socid", type="integer"),
 *     @OA\Property(property="lastname", type="string"),
 *     @OA\Property(property="firstname", type="string"),
 *     @OA\Property(property="email", type="string"),
 *     @OA\Property(property="phone_pro", type="string"),
 *     @OA\Property(property="phone_perso", type="string"),
 *     @OA\Property(property="phone_mobile", type="string"),
 *     @OA\Property(property="ref_ext", type="string")
 * )
 * @OA\Schema(
 *     schema="ExpenseLine",
 *     description="Serialized expense report line. Money fields are integer minor units.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="fk_c_type_fees", type="integer"),
 *     @OA\Property(property="date", type="string", format="date-time"),
 *     @OA\Property(property="qty", type="number", format="float"),
 *     @OA\Property(property="value_unit", type="integer", description="Minor units"),
 *     @OA\Property(property="vatrate", type="number", format="float"),
 *     @OA\Property(property="comments", type="string"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units")
 * )
 * @OA\Schema(
 *     schema="Expense",
 *     description="Serialized expense report. Money fields are integer minor units, dates ISO 8601 UTC.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="fk_user_author", type="integer"),
 *     @OA\Property(property="status", type="integer"),
 *     @OA\Property(property="paid", type="integer"),
 *     @OA\Property(property="date_debut", type="string", format="date-time"),
 *     @OA\Property(property="date_fin", type="string", format="date-time"),
 *     @OA\Property(property="total_ht", type="integer", description="Minor units"),
 *     @OA\Property(property="total_tva", type="integer", description="Minor units"),
 *     @OA\Property(property="total_ttc", type="integer", description="Minor units"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/ExpenseLine")),
 *     @OA\Property(property="thirdparty", ref="#/components/schemas/Thirdparty")
 * )
 * @OA\Schema(
 *     schema="ExpenseInput",
 *     description="Expense report create or update input. Money fields are integer minor units. Unknown fields are rejected with 400.",
 *     @OA\Property(property="fk_user_author", type="integer"),
 *     @OA\Property(property="date_debut", type="string"),
 *     @OA\Property(property="date_fin", type="string"),
 *     @OA\Property(property="note_public", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/ExpenseLine"))
 * )
 * @OA\Schema(
 *     schema="TaxRate",
 *     description="Serialized tax rate.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="code", type="string"),
 *     @OA\Property(property="taux", type="number", format="float"),
 *     @OA\Property(property="fk_pays", type="integer"),
 *     @OA\Property(property="active", type="integer"),
 *     @OA\Property(property="note", type="string")
 * )
 * @OA\Schema(
 *     schema="TaxRateInput",
 *     description="Tax rate create or update input. Unknown fields are rejected with 400.",
 *     required={"code","taux"},
 *     @OA\Property(property="code", type="string"),
 *     @OA\Property(property="taux", type="number", format="float"),
 *     @OA\Property(property="fk_pays", type="integer"),
 *     @OA\Property(property="active", type="integer"),
 *     @OA\Property(property="note", type="string")
 * )
 * @OA\Schema(
 *     schema="BusinessExpense",
 *     description="Serialized business expense. Amount is integer minor units, dates ISO 8601 UTC.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="category", type="string"),
 *     @OA\Property(property="amount", type="integer", description="Minor units"),
 *     @OA\Property(property="date", type="string", format="date-time"),
 *     @OA\Property(property="project", type="integer"),
 *     @OA\Property(property="notes", type="string"),
 *     @OA\Property(property="date_creation", type="string", format="date-time"),
 *     @OA\Property(property="date_modification", type="string", format="date-time")
 * )
 * @OA\Schema(
 *     schema="BusinessExpenseInput",
 *     description="Business expense create or update input. Amount is integer minor units. Unknown fields are rejected with 400.",
 *     required={"label","amount","date"},
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="amount", type="integer", description="Minor units"),
 *     @OA\Property(property="date", type="string"),
 *     @OA\Property(property="category", type="string"),
 *     @OA\Property(property="project", type="integer"),
 *     @OA\Property(property="notes", type="string")
 * )
 * @OA\Schema(
 *     schema="JournalEntry",
 *     description="Serialized accounting journal entry. Money fields are integer minor units, dates ISO 8601 UTC.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="piece_num", type="integer"),
 *     @OA\Property(property="doc_date", type="string", format="date", description="Pure DATE column, Y-m-d"),
 *     @OA\Property(property="doc_date_hour", type="string", format="date-time"),
 *     @OA\Property(property="doc_type", type="string"),
 *     @OA\Property(property="doc_ref", type="string"),
 *     @OA\Property(property="fk_doc", type="integer"),
 *     @OA\Property(property="fk_docdet", type="integer"),
 *     @OA\Property(property="thirdparty_code", type="string"),
 *     @OA\Property(property="subledger_account", type="string"),
 *     @OA\Property(property="subledger_label", type="string"),
 *     @OA\Property(property="numero_compte", type="string"),
 *     @OA\Property(property="label_compte", type="string"),
 *     @OA\Property(property="label_operation", type="string"),
 *     @OA\Property(property="debit", type="integer", description="Minor units"),
 *     @OA\Property(property="credit", type="integer", description="Minor units"),
 *     @OA\Property(property="montant", type="integer", description="Minor units"),
 *     @OA\Property(property="sens", type="string"),
 *     @OA\Property(property="multicurrency_amount", type="string", description="Decimal string with up to 8 fractional digits, because currency minor-unit counts vary"),
 *     @OA\Property(property="multicurrency_code", type="string"),
 *     @OA\Property(property="matching_general", type="integer"),
 *     @OA\Property(property="lettering_code", type="string"),
 *     @OA\Property(property="date_lettering", type="string", format="date-time"),
 *     @OA\Property(property="date_lim_reglement", type="string", format="date-time"),
 *     @OA\Property(property="fk_user_author", type="integer"),
 *     @OA\Property(property="fk_user_modif", type="integer"),
 *     @OA\Property(property="date_creation", type="string", format="date-time"),
 *     @OA\Property(property="fk_user", type="integer"),
 *     @OA\Property(property="code_journal", type="string"),
 *     @OA\Property(property="journal_label", type="string"),
 *     @OA\Property(property="date_validated", type="string", format="date-time"),
 *     @OA\Property(property="date_export", type="string", format="date-time"),
 *     @OA\Property(property="import_key", type="string")
 * )
 * @OA\Schema(
 *     schema="JournalEntryLineInput",
 *     description="One line of a manual journal entry. Amounts are integer minor units; exactly one of debit or credit must be non-zero.",
 *     required={"account_number"},
 *     @OA\Property(property="account_number", type="string", description="Must exist in the chart of accounts, active, same entity"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="debit", type="integer", description="Minor units, non-negative"),
 *     @OA\Property(property="credit", type="integer", description="Minor units, non-negative"),
 *     @OA\Property(property="subledger_account", type="string"),
 *     @OA\Property(property="subledger_label", type="string")
 * )
 * @OA\Schema(
 *     schema="JournalEntryInput",
 *     description="Manual journal entry (piece) creation. The piece must balance: total debit = total credit, in minor units. doc_date must fall on an open fiscal period (core rule).",
 *     required={"doc_date","doc_ref","code_journal","lines"},
 *     @OA\Property(property="doc_date", type="string", description="Epoch, Y-m-d H:i:s or ISO 8601; the calendar day written wins"),
 *     @OA\Property(property="doc_ref", type="string", description="Piece reference, required like the core UI Piece field, 300 chars max"),
 *     @OA\Property(property="doc_type", type="string", description="Defaults to manual"),
 *     @OA\Property(property="code_journal", type="string", description="Must be an active journal of the entity"),
 *     @OA\Property(property="journal_label", type="string", description="Defaults to the journal label"),
 *     @OA\Property(property="piece_num", type="integer", description="Defaults to MAX(piece_num)+1 of the entity; refused when already used"),
 *     @OA\Property(property="ref", type="string", description="30 chars max, defaults to the piece number as a string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/JournalEntryLineInput"))
 * )
 * @OA\Schema(
 *     schema="JournalEntryPiece",
 *     description="Created manual journal entry piece: header plus the serialized lines.",
 *     @OA\Property(property="piece_num", type="integer"),
 *     @OA\Property(property="ref", type="string"),
 *     @OA\Property(property="doc_date", type="string", format="date"),
 *     @OA\Property(property="doc_ref", type="string"),
 *     @OA\Property(property="doc_type", type="string"),
 *     @OA\Property(property="code_journal", type="string"),
 *     @OA\Property(property="journal_label", type="string"),
 *     @OA\Property(property="lines", type="array", @OA\Items(ref="#/components/schemas/JournalEntry"))
 * )
 * @OA\Schema(
 *     schema="AccountingAccount",
 *     description="Serialized chart of accounts row. Dates are ISO 8601 UTC.",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="datec", type="string", format="date-time"),
 *     @OA\Property(property="fk_pcg_version", type="string"),
 *     @OA\Property(property="pcg_type", type="string"),
 *     @OA\Property(property="account_number", type="string"),
 *     @OA\Property(property="account_parent", type="integer"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="labelshort", type="string"),
 *     @OA\Property(property="fk_accounting_category", type="integer"),
 *     @OA\Property(property="fk_user_author", type="integer"),
 *     @OA\Property(property="fk_user_modif", type="integer"),
 *     @OA\Property(property="active", type="integer"),
 *     @OA\Property(property="centralized", type="integer"),
 *     @OA\Property(property="reconcilable", type="integer"),
 *     @OA\Property(property="import_key", type="string")
 * )
 * @OA\Schema(
 *     schema="AccountBalance",
 *     description="Computed balance for one account. Debit, credit and balance are integer minor units; balance is debit minus credit.",
 *     @OA\Property(property="account_id", type="integer"),
 *     @OA\Property(property="account_number", type="string"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="date_from", type="string", format="date", nullable=true),
 *     @OA\Property(property="date_to", type="string", format="date", nullable=true),
 *     @OA\Property(property="debit", type="integer", description="Minor units"),
 *     @OA\Property(property="credit", type="integer", description="Minor units"),
 *     @OA\Property(property="balance", type="integer", description="Minor units, debit minus credit")
 * )
 * @OA\Schema(
 *     schema="TrialBalanceRow",
 *     description="Trial balance totals per account. Money fields are integer minor units; balance is debit minus credit.",
 *     @OA\Property(property="account_number", type="string"),
 *     @OA\Property(property="label", type="string"),
 *     @OA\Property(property="debit", type="integer", description="Minor units"),
 *     @OA\Property(property="credit", type="integer", description="Minor units"),
 *     @OA\Property(property="balance", type="integer", description="Minor units, debit minus credit")
 * )
 * @OA\Schema(
 *     schema="TrialBalanceTotals",
 *     description="Period totals across all accounts, integer minor units.",
 *     @OA\Property(property="debit", type="integer"),
 *     @OA\Property(property="credit", type="integer"),
 *     @OA\Property(property="balance", type="integer")
 * )
 */
class Restplus extends DolibarrApi
{
	/** @var string Route identifier scoping idempotency keys for invoice creation */
	private const IDEMPOTENCY_ENDPOINT_INVOICE = 'v1/invoices';

	/** @var string Route identifier scoping idempotency keys for credit note creation */
	private const IDEMPOTENCY_ENDPOINT_CREDIT_NOTE = 'v1/credit-notes';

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

	/** @var string Route identifier scoping idempotency keys for proposal creation */
	private const IDEMPOTENCY_ENDPOINT_PROPOSAL = 'v1/proposals';

	/** @var array<string,string> Proposal list sort whitelist, public name to SQL column */
	private const PROPOSAL_SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'date' => 't.datep',
		'total_ht' => 't.total_ht',
		'total_ttc' => 't.total_ttc',
	];

	/** @var string Route identifier scoping idempotency keys for payment creation */
	private const IDEMPOTENCY_ENDPOINT_PAYMENT = 'v1/payments';

	/** @var array<string,string> Payment list sort whitelist, public name to SQL column */
	private const PAYMENT_SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'date' => 't.datep',
		'amount' => 't.amount',
	];

	/** @var string Route identifier scoping idempotency keys for product creation */
	private const IDEMPOTENCY_ENDPOINT_PRODUCT = 'v1/products';

	/** @var array<string,string> Product list sort whitelist, public name to SQL column */
	private const PRODUCT_SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'label' => 't.label',
		'price' => 't.price',
		'date_creation' => 't.date_creation',
	];

	/** @var string Route identifier scoping idempotency keys for thirdparty creation */
	private const IDEMPOTENCY_ENDPOINT_THIRDPARTY = 'v1/thirdparties';

	/** @var string Route identifier scoping idempotency keys for contact creation */
	private const IDEMPOTENCY_ENDPOINT_CONTACT = 'v1/contacts';

	/** @var array<string,string> Contact list sort whitelist, public name to SQL column */
	private const CONTACT_SORTFIELDS = [
		'rowid' => 't.rowid',
		'lastname' => 't.lastname',
		'firstname' => 't.firstname',
		'email' => 't.email',
		'datec' => 't.datec',
	];

	/** @var string Route identifier scoping idempotency keys for expense creation */
	private const IDEMPOTENCY_ENDPOINT_EXPENSE = 'v1/expenses';

	/** @var array<string,string> Expense list sort whitelist, public name to SQL column */
	private const EXPENSE_SORTFIELDS = [
		'rowid' => 't.rowid',
		'ref' => 't.ref',
		'date_debut' => 't.date_debut',
		'total_ttc' => 't.total_ttc',
	];

	/** @var string Route identifier scoping idempotency keys for tax rate creation */
	private const IDEMPOTENCY_ENDPOINT_TAX_RATE = 'v1/tax-rates';

	/** @var array<string,string> Tax rate list sort whitelist, public name to SQL column */
	private const TAX_RATE_SORTFIELDS = [
		'rowid' => 't.rowid',
		'code' => 't.code',
		'taux' => 't.taux',
	];

	/** @var string Route identifier scoping idempotency keys for business expense creation */
	private const IDEMPOTENCY_ENDPOINT_BUSINESS_EXPENSE = 'v1/business-expenses';

	/** @var array<string,string> Business expense list sort whitelist, public name to SQL column */
	private const BUSINESS_EXPENSE_SORTFIELDS = [
		'rowid' => 't.rowid',
		'label' => 't.label',
		'category' => 't.category',
		'amount' => 't.amount',
		'date' => 't.date_expense',
	];

	/** @var array<string,string> Journal entry list sort whitelist */
	private const JOURNAL_ENTRY_SORTFIELDS = [
		'rowid' => 't.rowid',
		'date' => 't.doc_date',
		'piece_num' => 't.piece_num',
		'doc_ref' => 't.doc_ref',
		'account' => 't.numero_compte',
		'debit' => 't.debit',
		'credit' => 't.credit',
	];

	/** @var string Route identifier scoping idempotency keys for journal entry creation */
	private const IDEMPOTENCY_ENDPOINT_JOURNAL_ENTRY = 'v1/accounting/journal-entries';

	/** @var array<string,string> Chart of accounts sort whitelist */
	private const ACCOUNTING_ACCOUNT_SORTFIELDS = [
		'rowid' => 't.rowid',
		'account_number' => 't.account_number',
		'label' => 't.label',
		'pcg_type' => 't.pcg_type',
	];

	/** @var array<string,string> Trial balance sort whitelist */
	private const TRIAL_BALANCE_SORTFIELDS = [
		'account_number' => 'agg.numero_compte',
		'label' => 'acc.label',
		'debit' => 'agg.debit',
		'credit' => 'agg.credit',
	];

	/**
	 * @var RestplusSerializer Shared whitelist serializer for every resource shape
	 */
	private RestplusSerializer $serializer;

	/**
	 * @var RestplusPaymentAllocations Payment to invoice allocation reader
	 */
	private RestplusPaymentAllocations $paymentAllocations;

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
		$this->paymentAllocations = new RestplusPaymentAllocations($this->db);
	}

	/**
	 * Download a document as raw bytes with proper headers.
	 *
	 * Query parameters mirror the core download endpoint: modulepart,
	 * original_file and an optional subdir joined ahead of original_file.
	 * The object_id variant replaces original_file for the moduleparts
	 * whose documents live in the ref-named directory, with the same
	 * resolution as the build endpoint, and never generates a file.
	 * Access checks mirror core as well, so a consumer switches by changing
	 * one path segment only. Parameters are read with GETPOST because the
	 * module convention forbids raw superglobals.
	 *
	 * @url GET v1/documents/download
	 *
	 * @throws RestException 400 Bad value for parameter modulepart, original_file or object_id
	 * @throws RestException 403 Access denied
	 * @throws RestException 404 Object or file not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/documents/download",
	 *     summary="Download a document as raw bytes with proper headers",
	 *     description="Drop-in replacement for the core download endpoint, which returns a base64 JSON envelope. Parameters and access checks mirror core. The object_id variant resolves the document path from the object ref like the build endpoint does, but never generates a file: a missing document answers 404.",
	 *     @OA\Parameter(name="modulepart", in="query", required=true, description="Module part, e.g. facture", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="original_file", in="query", description="Relative file path, e.g. FA2412-0001/FA2412-0001.pdf. Required unless object_id is passed.", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="object_id", in="query", description="Object rowid. Read-only alternative to original_file for the moduleparts whose documents live in the ref-named directory. Never generates a file.", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="subdir", in="query", description="Optional subdirectory joined ahead of original_file", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Raw file bytes with Content-Type, Content-Disposition and Content-Length headers",
	 *         @OA\MediaType(mediaType="application/octet-stream", @OA\Schema(type="string", format="binary"))
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter modulepart, original_file or object_id", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Access denied, including path traversal attempts", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Object or file not found", @OA\JsonContent(ref="#/components/schemas/Error"))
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
		$modulepart = $this->getSingleValueParam('modulepart', 'alpha');
		$original_file = $this->getSingleValueParam('original_file');
		$objectId = RestplusDocumentDownload::parseObjectId($this->getSingleValueParam('object_id'));
		$subdir = $this->getSingleValueParam('subdir');

		if ($modulepart === '') {
			throw new RestException(400, 'bad value for parameter modulepart');
		}
		$modulepart = RestplusDocumentDownload::normalizeModulepart($modulepart, !empty(DolibarrApiAccess::$user->admin));

		if ($objectId > 0) {
			// Object id variant: fetch the object to learn its ref, derive the
			// ref-directory relative path and rejoin the shared pipeline. The
			// coarse read right check runs before the fetch so a caller without
			// any right on the module cannot probe object existence. Nothing is
			// generated here: a missing file answers 404 further down.
			$refClass = RestplusDocumentDownload::refDirectoryDocumentClass($modulepart);
			if ($refClass === null) {
				throw new RestException(400, 'bad value for parameter object_id');
			}
			if (!DolibarrApiAccess::$user->hasRight(...$refClass['read_rights'])) {
				throw new RestException(403, 'Insufficient rights');
			}
			require_once DOL_DOCUMENT_ROOT.$refClass['file'];
			$className = $refClass['class'];
			$object = new $className($this->db);
			if ($object->fetch($objectId) <= 0) {
				throw new RestException(404, 'Object with id='.$objectId.' not found');
			}
			$original_file = RestplusDocumentDownload::originalFileFromRef((string) $object->ref);
		}

		RestplusDocumentDownload::assertRequiredParams($modulepart, $original_file);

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

		if (!dol_is_file($original_file)) {
			dol_syslog("Try to download not found file ".dol_osencode($original_file), LOG_WARNING);
			throw new RestException(404, 'File not found');
		}

		// The connection stays open on purpose. The handler is shared with
		// the Dolibarr shutdown code, which still queries through it, and
		// PHP returns it at script end anyway.

		$this->streamDocumentFile($original_file);
	}

	/**
	 * Generate a document on demand and stream its raw bytes.
	 *
	 * Two input variants reach the same pipeline. original_file mirrors the
	 * core builddoc endpoint (relative path, object fetched from the file
	 * name). object_id fetches the object first and derives the ref
	 * directory path from it, which covers the moduleparts whose documents
	 * live in the ref-named directory; the other moduleparts keep working
	 * through original_file. Generation goes through the business layer
	 * (the object generateDocument method), never through the core API
	 * class, and the access checks mirror core builddoc in write mode.
	 *
	 * @url POST v1/documents/build
	 *
	 * @throws RestException 400 Bad value for parameter modulepart, original_file or object_id
	 * @throws RestException 403 Access denied, including path traversal attempts
	 * @throws RestException 404 Object or generated file not found
	 * @throws RestException 429 Rate limit exceeded
	 * @throws RestException 500 Error generating document
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/documents/build",
	 *     summary="Generate a document and stream its bytes",
	 *     description="Generate the document when absent (or when regenerate is passed) and stream the raw bytes, so the whole generate-then-download chain lives under the restplus root. Generation requires the write right on the module, like the core builddoc endpoint; the download endpoint requires the read right only. Supported moduleparts: facture, supplier_invoice, order, proposal, contract, shipment, expensereport, intervention and their core aliases.",
	 *     @OA\Parameter(name="modulepart", in="query", required=true, description="Module part, e.g. facture", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="original_file", in="query", description="Relative file path, e.g. FA2412-0001/FA2412-0001.pdf. Required unless object_id is passed.", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="object_id", in="query", description="Object rowid. Alternative to original_file for moduleparts whose documents live in the ref-named directory.", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="subdir", in="query", description="Optional subdirectory joined ahead of original_file", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="regenerate", in="query", description="Pass 1 or true to force regeneration of an existing document", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Raw file bytes with Content-Type, Content-Disposition and Content-Length headers",
	 *         @OA\MediaType(mediaType="application/octet-stream", @OA\Schema(type="string", format="binary"))
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter modulepart, original_file or object_id", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Access denied, including path traversal attempts", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Object or generated file not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=429, description="Rate limit exceeded", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Error generating document", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postDocumentBuild()
	{
		global $conf;

		// The API bootstrap loads files.lib.php but not security.lib.php.
		require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';

		$this->checkRateLimit();

		$modulepart = $this->getSingleValueParam('modulepart', 'alpha');
		$original_file = $this->getSingleValueParam('original_file');
		$objectId = (int) $this->getSingleValueParam('object_id');
		$subdir = $this->getSingleValueParam('subdir');
		$regenerateRaw = $this->getSingleValueParam('regenerate');
		$regenerate = ($regenerateRaw === '1' || strtolower($regenerateRaw) === 'true');

		if ($modulepart === '') {
			throw new RestException(400, 'bad value for parameter modulepart');
		}
		$modulepart = RestplusDocumentDownload::normalizeModulepart($modulepart, !empty(DolibarrApiAccess::$user->admin));

		$generable = RestplusDocumentDownload::refDirectoryDocumentClass($modulepart);
		if ($generable === null) {
			throw new RestException(403, 'Generation not available for this modulepart');
		}

		if ($objectId > 0) {
			// Object id variant: fetch the object to learn its ref, derive the
			// ref-directory relative path and rejoin the shared pipeline. The
			// coarse right check runs before the fetch so a caller without any
			// right on the module cannot probe object existence.
			if (!DolibarrApiAccess::$user->hasRight(...$generable['write_rights'])) {
				throw new RestException(403, 'Insufficient rights');
			}
			require_once DOL_DOCUMENT_ROOT.$generable['file'];
			$className = $generable['class'];
			$object = new $className($this->db);
			if ($object->fetch($objectId) <= 0) {
				throw new RestException(404, 'Object with id='.$objectId.' not found');
			}
			$original_file = RestplusDocumentDownload::originalFileFromRef((string) $object->ref);
		}

		RestplusDocumentDownload::assertRequiredParams($modulepart, $original_file);

		$relativefile = RestplusDocumentDownload::buildRelativeFile($original_file, $subdir);

		// Traversal check on the RAW relative path: the secure access lookup
		// below strips the dot segments, so checking its result only would
		// make this branch dead code.
		RestplusDocumentDownload::assertSafePath($relativefile);

		$entity = $conf->entity;
		$check_access = dol_check_secure_access_document($modulepart, $relativefile, $entity, DolibarrApiAccess::$user, '', 'write');
		$accessallowed = $check_access['accessallowed'];
		$sqlprotectagainstexternals = $check_access['sqlprotectagainstexternals'];
		$original_file = $check_access['original_file'];

		if (!$accessallowed) {
			throw new RestException(403);
		}
		if (!RestplusDocumentDownload::checkObjectAccess(DolibarrApiAccess::$user, $modulepart, $relativefile, 'write')) {
			throw new RestException(403, 'Access not allowed to the object of this document');
		}

		// External users only build documents of their own thirdparty, the
		// same restriction the download endpoint applies.
		if (DolibarrApiAccess::$user->socid > 0) {
			if ($sqlprotectagainstexternals) {
				$resql = $this->db->query($sqlprotectagainstexternals);
				if ($resql) {
					$num = $this->db->num_rows($resql);
					$i = 0;
					while ($i < $num) {
						$obj = $this->db->fetch_object($resql);
						if (DolibarrApiAccess::$user->socid != $obj->fk_soc) {
							throw new RestException(403, 'Not allowed to build documents with such a ref');
						}
						$i++;
					}
				}
			}
		}

		if ($regenerate || !dol_is_file($original_file)) {
			$this->generateDocumentFile($generable, $relativefile, $original_file);
		}

		$this->streamDocumentFile($original_file);
	}

	/**
	 * Generate the document file through the business layer.
	 *
	 * Mirrors the generation section of the core builddoc endpoint: the
	 * object is fetched from the file name, its directory must match, and
	 * the object generateDocument method writes the file. The core API
	 * class is never instantiated (module invariant).
	 *
	 * @param array{file: string, class: string, element: string, rights: array<int,string>} $generable Resolved class map entry
	 * @param string $relativefile  Relative file path used for the access check
	 * @param string $original_file Resolved absolute path of the document
	 * @return void
	 * @throws RestException 400, 404 or 500
	 */
	private function generateDocumentFile(array $generable, string $relativefile, string $original_file): void
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.$generable['file'];
		$className = $generable['class'];
		$object = new $className($this->db);

		// The object ref is the file name without extension, like core builddoc.
		$result = $object->fetch(0, preg_replace('/\.[^\.]+$/', '', basename($original_file)));
		if ($result < 0) {
			throw new RestException(500, 'Error when fetching the object of this document');
		}
		if ($result == 0) {
			throw new RestException(404, 'Object of this document not found');
		}
		// The access was checked on the directory of original_file, so it must
		// be the directory of the object found with the file name.
		if (dol_basename(dirname($relativefile)) !== dol_sanitizeFileName((string) $object->ref)) {
			throw new RestException(400, 'original_file must be into the directory of the object it is generated for');
		}

		$hidedetails = !getDolGlobalString('MAIN_GENERATE_DOCUMENTS_HIDE_DETAILS') ? 0 : 1;
		$hidedesc = !getDolGlobalString('MAIN_GENERATE_DOCUMENTS_HIDE_DESC') ? 0 : 1;
		$hideref = !getDolGlobalString('MAIN_GENERATE_DOCUMENTS_HIDE_REF') ? 0 : 1;

		// An empty model lets the object fall back to its configured default.
		$result = $object->generateDocument($object->model_pdf, $langs, $hidedetails, $hidedesc, $hideref);
		if ($result <= 0) {
			throw new RestException(500, 'Error generating document', array_merge(array($object->error), is_array($object->errors) ? $object->errors : array()));
		}
	}

	/**
	 * Stream a resolved document file as raw bytes and end the request.
	 *
	 * Shared by the download and build endpoints so the response headers
	 * cannot drift apart. Restler would JSON encode any returned value, so
	 * the bytes leave through direct headers and the exit stops the
	 * serializer from replacing the Content-Type header.
	 *
	 * @param string $original_file Resolved absolute path of the document
	 * @return void
	 * @throws RestException 404 When the file is missing
	 */
	private function streamDocumentFile(string $original_file): void
	{
		if (!dol_is_file($original_file)) {
			throw new RestException(404, 'File not found');
		}
		$filename = basename($original_file);
		header('Content-Type: '.dol_mimetype($filename));
		header('Content-Disposition: '.RestplusDocumentDownload::buildContentDisposition($filename));
		header('Content-Length: '.((int) dol_filesize($original_file)));
		readfileLowMemory(dol_osencode($original_file));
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
	 * @url GET v1/credit-notes
	 *
	 * @throws RestException 400 Bad value for parameter status, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/credit-notes",
	 *     summary="List credit notes with paging, filtering, sorting and on demand embeds",
	 *     description="A zero match list answers 200 with an empty data array. External users (socid > 0) are refused: credit notes are a company level resource.",
	 *     @OA\Parameter(name="page", in="query", description="Page index, default 0", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", description="Page size, default 100, max 1000", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"draft","validated","paid","cancelled"})),
	 *     @OA\Parameter(name="thirdparty_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="source_invoice_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="ref_ext", in="query", description="Exact match on external reference after trim", @OA\Schema(type="string")),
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
	public function getCreditNoteList()
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		RestplusCreditNote::assertInternalUser((int) DolibarrApiAccess::$user->socid);

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = $this->getSingleValueParam('status');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sourceId = GETPOSTINT('source_invoice_id');
		$refExt = $this->getSingleValueParam('ref_ext');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::INVOICE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'facture AS t';
		$sql .= ' INNER JOIN '.$this->db->prefix().'societe AS s ON (s.rowid = t.fk_soc)';
		$sql .= ' WHERE t.entity IN ('.getEntity('invoice').')';
		$sql .= ' AND t.type = '.Facture::TYPE_CREDIT_NOTE;
		if ($thirdpartyId > 0) {
			$sql .= ' AND t.fk_soc = '.((int) $thirdpartyId);
		}
		if ($sourceId > 0) {
			$sql .= ' AND t.fk_facture_source = '.((int) $sourceId);
		}
		if (!DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.fk_soc', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::invoiceStatusSql($status);
		$sql .= RestplusListQuery::invoiceRefExtSql($refExt, $this->db->escape(...));

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving credit note list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving credit note list');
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
			dol_syslog(__METHOD__.' SQL error when counting credit note list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving credit note list');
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
					$this->listBaseUrl('v1/credit-notes'),
					$this->currentListParams(array('status', 'thirdparty_id', 'source_invoice_id', 'ref_ext', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one credit note.
	 *
	 * @param int $id Credit note rowid
	 * @return array<string,mixed> Serialized credit note
	 *
	 * @url GET v1/credit-notes/{id}
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/credit-notes/{id}",
	 *     summary="Get one credit note",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized credit note", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getCreditNote($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		RestplusCreditNote::assertInternalUser((int) DolibarrApiAccess::$user->socid);
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$invoice = new Facture($this->db);
		if ($invoice->fetch(((int) $id)) <= 0 || (int) $invoice->type !== Facture::TYPE_CREDIT_NOTE) {
			throw new RestException(404, 'Credit note with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw new RestException(403, 'Access not allowed on credit note for login '.DolibarrApiAccess::$user->login);
		}
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));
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
	 * Validate a draft credit note.
	 *
	 * @param int $id Credit note rowid
	 * @return array<string,mixed> Serialized credit note
	 *
	 * @url POST v1/credit-notes/{id}/validate
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/credit-notes/{id}/validate",
	 *     summary="Validate a draft credit note",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized credit note", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="State conflict", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postCreditNoteValidate($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		RestplusCreditNote::assertInternalUser((int) DolibarrApiAccess::$user->socid);
		return $this->idempotentPost('v1/credit-notes/'.((int) $id).'/validate', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$invoice = new Facture($this->db);
			if ($invoice->fetch(((int) $id)) <= 0 || (int) $invoice->type !== Facture::TYPE_CREDIT_NOTE) {
				throw new RestException(404, 'Credit note with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
				throw new RestException(403, 'Access not allowed on credit note for login '.DolibarrApiAccess::$user->login);
			}
			$result = $invoice->validate(DolibarrApiAccess::$user);
			if ($result < 0) {
				throw new RestException(400, 'Error validating credit note. '.$invoice->errorsToString());
			}
			$invoice->fetch($invoice->id);
			$invoice->getLinesArray();
			return $this->serializer->serializeInvoice($invoice);
		});
	}

	/**
	 * Delete a draft credit note.
	 *
	 * @param int $id Credit note rowid
	 * @return array<string,mixed>
	 *
	 * @url DELETE v1/credit-notes/{id}
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/credit-notes/{id}",
	 *     summary="Delete a draft credit note",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Deleted", @OA\JsonContent(type="object")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="State conflict", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteCreditNote($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		RestplusCreditNote::assertInternalUser((int) DolibarrApiAccess::$user->socid);
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$invoice = new Facture($this->db);
		if ($invoice->fetch(((int) $id)) <= 0 || (int) $invoice->type !== Facture::TYPE_CREDIT_NOTE) {
			throw new RestException(404, 'Credit note with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw new RestException(403, 'Access not allowed on credit note for login '.DolibarrApiAccess::$user->login);
		}
		if ((int) $invoice->statut !== 0) {
			throw new RestException(409, 'Only draft credit notes can be deleted');
		}
		$result = $invoice->delete(DolibarrApiAccess::$user);
		// Core answers 0 when the delete is refused (not erasable) and a
		// negative value on error: neither means the credit note is gone.
		RestplusCreditNote::assertDeleteSucceeded((int) $result, (string) $invoice->error);
		return array('id' => (int) $id, 'deleted' => true);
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
	 *     @OA\Parameter(name="ref_ext", in="query", description="Exact match on external reference after trim", @OA\Schema(type="string")),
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
		$status = $this->getSingleValueParam('status');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$refExt = $this->getSingleValueParam('ref_ext');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::INVOICE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));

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
		$sql .= RestplusListQuery::invoiceRefExtSql($refExt, $this->db->escape(...));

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
					$this->currentListParams(array('status', 'thirdparty_id', 'ref_ext', 'sortfield', 'sortorder', 'include', 'pageSize'))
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
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty, payments, creditnotes", @OA\Schema(type="string")),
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

		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty', 'payments', 'creditnotes'));
		$this->applyInvoiceLinesInclude($invoice, $include);

		$thirdparty = null;
		if (in_array('thirdparty', $include, true) && $invoice->socid > 0) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($invoice->socid) <= 0) {
				$thirdparty = null;
			}
		}

		if (in_array('payments', $include, true)) {
			require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
			$invoice->payments = $this->fetchInvoicePayments((int) $invoice->id);
		}

		if (in_array('creditnotes', $include, true)) {
			$invoice->creditnotes = $this->fetchCreditNotesForInvoice((int) $invoice->id);
		}

		return $this->serializer->serializeInvoice($invoice, $thirdparty);
	}

	/**
	 * Delete a draft invoice.
	 *
	 * Only the draft status is deletable. A validated invoice carries a
	 * legal number and possibly payments, so erasing it would break the
	 * numbering sequence. Credit notes are refused here and keep their
	 * own endpoint, which external users cannot reach.
	 *
	 * @param int $id Invoice rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/invoices/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Invoice not found
	 * @throws RestException 409 Non draft invoice or deletion refused
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/invoices/{id}",
	 *     summary="Delete a draft invoice",
	 *     description="Only draft invoices can be deleted. Validated, paid or cancelled invoices answer 409. Credit notes answer 404 and keep their own endpoint.",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Invoice rowid", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Non draft invoice or deletion refused", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteInvoice($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

		$invoice = new Facture($this->db);
		if ($invoice->fetch(((int) $id)) <= 0 || (int) $invoice->type !== Facture::TYPE_STANDARD) {
			throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
		}
		RestplusInvoiceDelete::assertDraftStatus((int) $invoice->statut);

		$result = $invoice->delete(DolibarrApiAccess::$user);
		// Core answers 0 when the delete is refused and a negative value on
		// error: neither means the invoice is gone.
		RestplusInvoiceDelete::assertDeleteSucceeded((int) $result, (string) $invoice->error);

		return array('id' => (int) $id, 'ref' => $invoice->ref, 'deleted' => true);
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
	 *     @OA\Parameter(name="ref_ext", in="query", description="Exact match on external reference after trim", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="email", in="query", description="Exact match on email after trim. Case-insensitive under the default MySQL collations, case-sensitive on PostgreSQL.", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="vat", in="query", description="Exact match on VAT number after trim", @OA\Schema(type="string")),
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
		$status = $this->getSingleValueParam('status');
		$refExt = $this->getSingleValueParam('ref_ext');
		$email = $this->getSingleValueParam('email');
		$vat = $this->getSingleValueParam('vat');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::THIRDPARTY_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array());

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'societe AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('societe').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			$sql .= ' AND t.rowid = '.((int) DolibarrApiAccess::$user->socid);
		} elseif (!DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.rowid', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::thirdpartyStatusSql($status);
		$sql .= RestplusListQuery::thirdpartyFilterSql('ref_ext', $refExt, $this->db->escape(...));
		$sql .= RestplusListQuery::thirdpartyFilterSql('email', $email, $this->db->escape(...));
		$sql .= RestplusListQuery::thirdpartyFilterSql('vat', $vat, $this->db->escape(...));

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
					$this->currentListParams(array('status', 'ref_ext', 'email', 'vat', 'sortfield', 'sortorder', 'pageSize'))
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

		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('contacts'));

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
	 *     description="Atomic header plus lines inside one database transaction. Core triggers like BILL_CREATE fire normally. A failing line rolls back the whole invoice. Honors the Idempotency-Key header: a replayed request returns the stored response with X-Restplus-Idempotent-Replay set to true. Credit notes (type=2) and fk_facture_source are refused with a 400: use POST /v1/credit-notes, which validates the source invoice.",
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

		// Credit notes go through the dedicated endpoints, which validate the
		// source invoice; this route must not stay a back door around them.
		RestplusCreditNote::assertStandardInvoicePayload($data);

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
	 * Create a credit note with its lines in one call, linked to its source invoice.
	 *
	 * Same atomic header plus lines transaction as POST /v1/invoices, with
	 * the source invoice validated first: it must exist, belong to the same
	 * entity and to the payload thirdparty, not be a credit note itself,
	 * and be visible to the caller. Core inserts fk_facture_source raw and
	 * consumes deposit credits at validation with no entity filter, so an
	 * unvalidated source would be a cross-entity write primitive. External
	 * users are refused: a credit note consumes company level credits.
	 *
	 * @param array $request_data Core header field names plus an optional lines array, fk_facture_source required
	 * @return array<string,mixed> Full serialized credit note resource, money in integer minor units
	 *
	 * @url POST v1/credit-notes
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed, unknown field, rejected line or unusable source invoice
	 * @throws RestException 401 Authentication required
	 * @throws RestException 403 Rights missing, external user or source access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/credit-notes",
	 *     summary="Create a credit note with its lines in one call",
	 *     description="Atomic header plus lines inside one database transaction, linked to its source invoice through fk_facture_source. The source invoice is validated (same entity, same thirdparty, not a credit note, visible to the caller). Honors the Idempotency-Key header like POST /v1/invoices. External users are refused.",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", description="Makes the create safe to retry. Same key + same payload replays the stored response, same key + different payload answers 422, concurrent same key answers 409.", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/InvoiceInput")),
	 *     @OA\Response(response=201, description="Full serialized credit note, lines included", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=400, description="Validation failed, unknown field, rejected line or unusable source invoice", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=401, description="Authentication required", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing, external user or source access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postCreditNote($request_data = null)
	{
		$this->checkRateLimit();

		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		RestplusCreditNote::assertInternalUser((int) DolibarrApiAccess::$user->socid);

		$data = is_array($request_data) ? $request_data : array();
		if (empty($data['fk_facture_source'])) {
			throw new RestException(400, 'fk_facture_source is required for a credit note');
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$data['type'] = Facture::TYPE_CREDIT_NOTE;

		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_CREDIT_NOTE, $data, function () use ($data) {
			$this->assertCreditNoteSource($data);
			return $this->createInvoice($data);
		}, 201);
	}

	/**
	 * Validate the source invoice of a credit note payload.
	 *
	 * The fetch and the caller access check stay in the API class because
	 * they need the database and the session user; the decision rules are
	 * pure and live in RestplusCreditNote so the unit suite covers them.
	 *
	 * @param array<string,mixed> $data Credit note payload with fk_facture_source set
	 * @return void
	 * @throws RestException 400 or 403 When the source invoice is unusable
	 */
	private function assertCreditNoteSource(array $data): void
	{
		global $conf;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

		$sourceId = (int) $data['fk_facture_source'];
		$source = new Facture($this->db);
		$fetched = $source->fetch($sourceId);
		$accessAllowed = $fetched > 0 && DolibarrApi::_checkAccessToResource('facture', $source->id);

		RestplusCreditNote::assertSourceUsable(
			$fetched > 0 ? $source : null,
			isset($data['socid']) ? (int) $data['socid'] : 0,
			(int) $conf->entity,
			$accessAllowed
		);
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
	private function fetchInvoicePayments(int $invoiceId): array
	{
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		$sql = 'SELECT p.rowid';
		$sql .= ' FROM '.$this->db->prefix().'paiement AS p';
		$sql .= ' INNER JOIN '.$this->db->prefix().'paiement_facture AS pf ON pf.fk_paiement = p.rowid';
		$sql .= ' WHERE pf.fk_facture = '.((int) $invoiceId);
		$sql .= ' AND p.entity IN ('.getEntity('invoice').')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			// The SQL error stays in the log: the client gets a generic message.
			dol_syslog(__METHOD__.' SQL error when retrieving invoice payments: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving invoice payments');
		}
		$payments = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$payment = new Paiement($this->db);
			if ($payment->fetch((int) $obj->rowid) > 0) {
				$payments[] = $payment;
			}
		}
		$this->db->free($resql);
		$this->attachPaymentAllocations($payments);
		return $payments;
	}

	/**
	 * Fetch the credit notes linked to an invoice, for the creditnotes embed.
	 *
	 * Entity scoped like every invoice query of the module. The linked
	 * credit notes are returned as Facture objects so the serializer
	 * applies the same whitelist as every other invoice shape.
	 *
	 * @param int $invoiceId Source invoice rowid
	 * @return array<int,Facture> Linked credit notes, empty when none
	 * @throws RestException 503 Database error
	 */
	private function fetchCreditNotesForInvoice(int $invoiceId): array
	{
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'facture AS t';
		$sql .= ' WHERE t.fk_facture_source = '.((int) $invoiceId);
		$sql .= ' AND t.type = '.Facture::TYPE_CREDIT_NOTE;
		$sql .= ' AND t.entity IN ('.getEntity('invoice').')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving credit notes: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving credit notes');
		}
		$creditnotes = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$creditnote = new Facture($this->db);
			if ($creditnote->fetch((int) $obj->rowid) > 0) {
				$creditnotes[] = $creditnote;
			}
		}
		$this->db->free($resql);
		return $creditnotes;
	}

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
		$status = $this->getSingleValueParam('status');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::RECURRING_INVOICE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines'));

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
		$status = $this->getSingleValueParam('status');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::ORDER_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));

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

		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));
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
	 * Run a POST endpoint behind the Idempotency-Key contract.
	 *
	 * @param string   $endpoint   Route identifier scoping the key
	 * @param array    $data       Request payload hashed for replay detection
	 * @param callable $callback   Produces the response array
	 * @param int      $statusCode HTTP status stored with the response
	 * @return mixed Response array
	 * @throws RestException 409, 422 or whatever the callback throws
	 */
	private function idempotentPost(string $endpoint, array $data, callable $callback, int $statusCode = 200)
	{
		$key = isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) ? trim((string) $_SERVER['HTTP_IDEMPOTENCY_KEY']) : '';
		if ($key === '') {
			return $callback();
		}

		$idempotency = new RestplusIdempotency($this->db);
		$requestHash = RestplusIdempotency::hashRequest($data);
		$userId = (int) DolibarrApiAccess::$user->id;
		$decision = $idempotency->check($key, $endpoint, $userId, $requestHash);
		if ($decision['status'] === RestplusIdempotency::STATUS_MISMATCH) {
			throw new RestException(422, 'Idempotency key was already used with a different payload');
		}
		if ($decision['status'] === RestplusIdempotency::STATUS_CONCURRENT) {
			throw new RestException(409, 'Idempotency key is already being processed');
		}
		if ($decision['status'] === RestplusIdempotency::STATUS_REPLAY) {
			header('X-Restplus-Idempotent-Replay: true');
			return json_decode((string) $decision['response_body'], true);
		}

		try {
			$response = $callback();
		} catch (\Throwable $e) {
			$idempotency->release($key, $endpoint, $userId, $requestHash);
			throw $e;
		}

		if ($idempotency->store($key, $endpoint, $userId, $requestHash, $statusCode, (string) json_encode($response)) < 0) {
			dol_syslog(__METHOD__.' Failed to store the idempotency response: '.$this->db->lasterror(), LOG_ERR);
		}

		return $response;
	}

	/**
	 * Fetch a thirdparty and enforce the API user access on it.
	 *
	 * @param int $socid Thirdparty rowid
	 * @return Societe Fetched thirdparty
	 * @throws RestException 404 or 403
	 */
	private function fetchAccessibleThirdparty(int $socid): Societe
	{
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch($socid) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.$socid.' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}
		return $thirdparty;
	}

	/**
	 * Send a document by email through the core mailer.
	 *
	 * @param object  $object        Business object carrying the document
	 * @param Societe $thirdparty    Recipient thirdparty
	 * @param string  $triggerCode   Trigger fired after a successful send
	 * @param string  $explicitEmail Overrides the thirdparty email when set
	 * @param string  $subject       Mail subject
	 * @param string  $body          Mail body
	 * @return array{id: int, sent: bool, to: string}
	 * @throws RestException 400 or 500
	 */
	private function sendDocumentByEmail(object $object, Societe $thirdparty, string $triggerCode, string $explicitEmail, string $subject, string $body): array
	{
		global $conf;

		$to = trim($explicitEmail) !== '' ? trim($explicitEmail) : trim((string) $thirdparty->email);
		if ($to === '' || !isValidEmail($to)) {
			throw new RestException(400, 'No valid recipient email');
		}
		$from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', getDolGlobalString('MAIN_INFO_SOCIETE_MAIL', ''));
		if ($from === '') {
			throw new RestException(500, 'No sender email is configured');
		}

		$attachments = array();
		$mimetypes = array();
		$names = array();
		if (method_exists($object, 'generateDocument')) {
			require_once DOL_DOCUMENT_ROOT.'/core/class/translate.class.php';
			$langs = new Translate('', $conf);
			$langs->setDefaultLang((string) (!empty($thirdparty->default_lang) ? $thirdparty->default_lang : $conf->lang));
			$model = isset($object->model_pdf) ? (string) $object->model_pdf : '';
			if ($object->generateDocument($model, $langs) > 0 && !empty($object->last_main_doc)) {
				$path = DOL_DATA_ROOT.'/'.$object->last_main_doc;
				if (is_file($path)) {
					$attachments[] = $path;
					$mimetypes[] = dol_mimetype($path);
					$names[] = basename($path);
				}
			}
		}

		require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
		$mail = new CMailFile($subject, $to, $from, $body, $attachments, $mimetypes, $names);
		if (!$mail->sendfile()) {
			throw new RestException(500, 'Failed to send email: '.$mail->error);
		}
		if ($triggerCode !== '') {
			$object->call_trigger($triggerCode, DolibarrApiAccess::$user);
		}

		return array('id' => (int) $object->id, 'sent' => true, 'to' => $to);
	}

	/**
	 * List proposals with paging, filtering, sorting and on demand embeds.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/proposals
	 *
	 * @throws RestException 400 Bad value for a list parameter
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/proposals",
	 *     summary="List proposals with paging, filtering, sorting and on demand embeds",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"draft","validated","signed","refused","billed"})),
	 *     @OA\Parameter(name="thirdparty_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","ref","date","total_ht","total_ttc"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Paged proposal list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Proposal")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for a list parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getProposalList()
	{
		if (!DolibarrApiAccess::$user->hasRight('propal', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = $this->getSingleValueParam('status');
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::PROPOSAL_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));

		$sql = 'SELECT t.rowid FROM '.$this->db->prefix().'propal AS t';
		$sql .= ' INNER JOIN '.$this->db->prefix().'societe AS s ON (s.rowid = t.fk_soc)';
		$sql .= ' WHERE t.entity IN ('.getEntity('propal').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			$sql .= ' AND t.fk_soc = '.((int) DolibarrApiAccess::$user->socid);
		} elseif ($thirdpartyId > 0) {
			$sql .= ' AND t.fk_soc = '.((int) $thirdpartyId);
		}
		if (!DolibarrApiAccess::$user->socid && !DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.fk_soc', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::proposalStatusSql($status);

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);
		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving proposal list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving proposal list');
		}
		$proposals = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$proposal = new Propal($this->db);
			if ($proposal->fetch($obj->rowid) > 0) {
				if (in_array('lines', $include, true)) {
					$proposal->fetch_lines();
				}
				$proposals[] = $proposal;
			}
		}
		$this->db->free($resql);

		$thirdpartyBySocid = array();
		if (in_array('thirdparty', $include, true)) {
			$socids = array();
			foreach ($proposals as $proposal) {
				$socids[(int) $proposal->socid] = (int) $proposal->socid;
			}
			$thirdpartyBySocid = $this->fetchThirdpartiesBySocid(array_values($socids));
		}

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting proposal list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving proposal list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeProposalList($proposals, $thirdpartyBySocid),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/proposals'),
					$this->currentListParams(array('status', 'thirdparty_id', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one proposal with on demand embeds.
	 *
	 * @param int $id Proposal rowid
	 * @return array<string,mixed> Serialized proposal
	 *
	 * @url GET v1/proposals/{id}
	 *
	 * @throws RestException 400 Bad include value
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Proposal not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/proposals/{id}",
	 *     summary="Get one proposal with on demand embeds",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized proposal", @OA\JsonContent(ref="#/components/schemas/Proposal")),
	 *     @OA\Response(response=400, description="Bad value for parameter include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Proposal not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getProposal($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('propal', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$proposal = new Propal($this->db);
		if ($proposal->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Proposal with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('propal', $proposal->id)) {
			throw new RestException(403, 'Access not allowed on proposal for login '.DolibarrApiAccess::$user->login);
		}

		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));
		if (in_array('lines', $include, true)) {
			$proposal->fetch_lines();
		}
		$thirdparty = null;
		if (in_array('thirdparty', $include, true) && $proposal->socid > 0) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch($proposal->socid) <= 0) {
				$thirdparty = null;
			}
		}

		return $this->serializer->serializeProposal($proposal, $thirdparty);
	}

	/**
	 * Create a proposal with its lines in one call.
	 *
	 * @param array $request_data Boundary fields plus an optional lines array
	 * @return array<string,mixed> Serialized proposal
	 *
	 * @url POST v1/proposals
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or thirdparty access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/proposals",
	 *     summary="Create a proposal with its lines in one call",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ProposalInput")),
	 *     @OA\Response(response=201, description="Serialized proposal", @OA\JsonContent(ref="#/components/schemas/Proposal")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postProposal($request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('propal', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_PROPOSAL, $data, function () use ($data) {
			return $this->createProposal($data);
		}, 201);
	}

	/**
	 * @param array<string,mixed> $data Validated payload
	 * @return array<string,mixed>
	 */
	private function createProposal(array $data): array
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

		$input = RestplusResourceInput::proposal();
		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$socid = (int) $data['socid'];
		$this->fetchAccessibleThirdparty($socid);
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$proposal = new Propal($this->db);
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				$proposal->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $proposal);
			}
			$proposal->$field = $value;
		}
		if (empty($data['date'])) {
			$proposal->date = dol_now();
		}
		$proposal->datep = $proposal->date;

		$this->db->begin();
		if ($proposal->create(DolibarrApiAccess::$user) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error creating proposal', array_merge(array($proposal->error), $proposal->errors));
		}
		$lines = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : array();
		foreach ($lines as $index => $lineData) {
			if (!is_array($lineData) || $this->addProposalLine($proposal, $input->normalizeLine($lineData)) < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to insert line '.$index.'. '.$proposal->errorsToString());
			}
		}
		$this->db->commit();

		$proposal->fetch($proposal->id);
		$proposal->fetch_lines();
		return $this->serializer->serializeProposal($proposal);
	}

	/**
	 * Add one validated line to a draft proposal.
	 *
	 * @param Propal $proposal Proposal being built
	 * @param array<string,mixed> $line Normalized line values
	 * @return int Line id or negative value on failure
	 */
	private function addProposalLine(Propal $proposal, array $line): int
	{
		$desc = sanitizeVal(isset($line['desc']) ? (string) $line['desc'] : '', 'restricthtml');
		$label = sanitizeVal(isset($line['label']) ? (string) $line['label'] : '');
		$subprice = isset($line['subprice']) ? $line['subprice'] : 0;
		return $proposal->addline(
			$desc,
			$subprice,
			isset($line['qty']) ? $line['qty'] : 0,
			isset($line['tva_tx']) ? $line['tva_tx'] : 0,
			isset($line['localtax1_tx']) ? $line['localtax1_tx'] : 0,
			isset($line['localtax2_tx']) ? $line['localtax2_tx'] : 0,
			isset($line['fk_product']) ? $line['fk_product'] : 0,
			isset($line['remise_percent']) ? $line['remise_percent'] : 0,
			isset($line['price_base_type']) ? $line['price_base_type'] : 'HT',
			$subprice,
			isset($line['info_bits']) ? $line['info_bits'] : 0,
			isset($line['product_type']) ? $line['product_type'] : 0,
			isset($line['rang']) ? $line['rang'] : -1,
			isset($line['special_code']) ? $line['special_code'] : 0,
			isset($line['fk_parent_line']) ? $line['fk_parent_line'] : 0,
			isset($line['fk_fournprice']) ? $line['fk_fournprice'] : 0,
			isset($line['pa_ht']) ? $line['pa_ht'] : 0,
			$label,
			isset($line['date_start']) ? $line['date_start'] : '',
			isset($line['date_end']) ? $line['date_end'] : '',
			isset($line['array_options']) ? $line['array_options'] : array(),
			isset($line['fk_unit']) ? $line['fk_unit'] : null,
			isset($line['origin']) ? $line['origin'] : '',
			isset($line['origin_id']) ? $line['origin_id'] : 0,
			0,
			isset($line['fk_remise_except']) ? $line['fk_remise_except'] : 0
		);
	}

	/**
	 * Update a proposal header and optionally replace its lines.
	 *
	 * @param int $id Proposal rowid
	 * @param array $request_data Partial header and optional lines
	 * @return array<string,mixed> Serialized proposal
	 *
	 * @url PUT v1/proposals/{id}
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Proposal or thirdparty not found
	 * @throws RestException 409 Lines changed on a non draft proposal
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/proposals/{id}",
	 *     summary="Update a proposal header and optionally replace its lines",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ProposalInput")),
	 *     @OA\Response(response=200, description="Serialized proposal", @OA\JsonContent(ref="#/components/schemas/Proposal")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Proposal not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Lines changed on a non draft proposal", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putProposal($id, $request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('propal', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::proposal();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}

		$proposal = new Propal($this->db);
		if ($proposal->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Proposal with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('propal', $proposal->id)) {
			throw new RestException(403, 'Access not allowed on proposal for login '.DolibarrApiAccess::$user->login);
		}
		if (isset($data['socid']) && ((int) $data['socid']) !== ((int) $proposal->socid)) {
			$this->fetchAccessibleThirdparty((int) $data['socid']);
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		if (array_key_exists('lines', $data) && (int) $proposal->statut !== Propal::STATUS_DRAFT) {
			throw new RestException(409, 'Only a draft proposal can have its lines replaced');
		}

		$header = $input->normalizeHeader($data);
		foreach ($header as $field => $value) {
			if ($field === 'caller') {
				$proposal->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $proposal);
			}
			$proposal->$field = $value;
		}
		if (array_key_exists('date', $header)) {
			$proposal->datep = $proposal->date;
		}

		$this->db->begin();
		if ($proposal->update(DolibarrApiAccess::$user, 1) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating proposal', array_merge(array($proposal->error), $proposal->errors));
		}
		if (array_key_exists('lines', $data) && is_array($data['lines'])) {
			$proposal->fetch_lines();
			foreach ($proposal->lines as $oldLine) {
				if ($proposal->deleteLine((int) $oldLine->id, (int) $proposal->id) < 0) {
					$this->db->rollback();
					throw new RestException(500, 'Error updating proposal lines', array_merge(array($proposal->error), $proposal->errors));
				}
			}
			foreach ($data['lines'] as $index => $lineData) {
				if (!is_array($lineData) || $this->addProposalLine($proposal, $input->normalizeLine($lineData)) < 0) {
					$this->db->rollback();
					throw new RestException(400, 'Unable to insert line '.$index.'. '.$proposal->errorsToString());
				}
			}
		}
		$proposal->fetch($proposal->id);
		$proposal->fetch_lines();
		if ($proposal->call_trigger('PROPAL_MODIFY', DolibarrApiAccess::$user) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating proposal', array_merge(array($proposal->error), $proposal->errors));
		}
		$this->db->commit();

		return $this->serializer->serializeProposal($proposal);
	}

	/**
	 * Delete a draft proposal.
	 *
	 * @param int $id Proposal rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/proposals/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Proposal not found
	 * @throws RestException 409 Proposal is not a draft
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/proposals/{id}",
	 *     summary="Delete a draft proposal",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Proposal not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Proposal is not a draft", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteProposal($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('propal', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
		$proposal = new Propal($this->db);
		if ($proposal->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Proposal with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('propal', $proposal->id)) {
			throw new RestException(403, 'Access not allowed on proposal for login '.DolibarrApiAccess::$user->login);
		}
		if ((int) $proposal->statut !== Propal::STATUS_DRAFT) {
			throw new RestException(409, 'Only a draft proposal can be deleted');
		}
		if ($proposal->delete(DolibarrApiAccess::$user) < 0) {
			throw new RestException(500, 'Error deleting proposal', array_merge(array($proposal->error), $proposal->errors));
		}
		return array('id' => (int) $id, 'ref' => $proposal->ref, 'deleted' => true);
	}

	/**
	 * Validate a proposal.
	 *
	 * @param int $id Proposal rowid
	 * @return array<string,mixed> Serialized proposal
	 *
	 * @url POST v1/proposals/{id}/validate
	 *
	 * @throws RestException 400 Validation refused
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Proposal not found
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/proposals/{id}/validate",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Validate a proposal",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized proposal", @OA\JsonContent(ref="#/components/schemas/Proposal")),
	 *     @OA\Response(response=400, description="Validation refused", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Proposal not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postProposalValidate($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('propal', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		return $this->idempotentPost('v1/proposals/'.((int) $id).'/validate', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
			$proposal = new Propal($this->db);
			if ($proposal->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Proposal with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('propal', $proposal->id)) {
				throw new RestException(403, 'Access not allowed on proposal for login '.DolibarrApiAccess::$user->login);
			}
			$result = $proposal->valid(DolibarrApiAccess::$user);
			if ($result < 0) {
				throw new RestException(400, 'Error validating proposal. '.$proposal->errorsToString());
			}
			$proposal->fetch($proposal->id);
			$proposal->fetch_lines();
			return $this->serializer->serializeProposal($proposal);
		});
	}

	/**
	 * Close a proposal as signed or refused.
	 *
	 * @param int $id Proposal rowid
	 * @param array $request_data Status signed or refused and optional note_private
	 * @return array<string,mixed> Serialized proposal
	 *
	 * @url POST v1/proposals/{id}/close
	 *
	 * @throws RestException 400 Invalid status
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Proposal not found
	 * @throws RestException 500 Closure failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/proposals/{id}/close",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Close a proposal as signed or refused",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(type="object",
	 *         @OA\Property(property="status", type="string", enum={"signed","refused"}),
	 *         @OA\Property(property="note_private", type="string")
	 *     )),
	 *     @OA\Response(response=200, description="Serialized proposal", @OA\JsonContent(ref="#/components/schemas/Proposal")),
	 *     @OA\Response(response=400, description="Invalid status", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Proposal not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Closure failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postProposalClose($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('propal', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		$status = isset($data['status']) ? strtolower(trim((string) $data['status'])) : '';
		if ($status !== 'signed' && $status !== 'refused') {
			throw new RestException(400, "Field 'status' must be one of: signed, refused");
		}
		return $this->idempotentPost('v1/proposals/'.((int) $id).'/close', $data, function () use ($id, $data, $status) {
			require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
			$proposal = new Propal($this->db);
			if ($proposal->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Proposal with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('propal', $proposal->id)) {
				throw new RestException(403, 'Access not allowed on proposal for login '.DolibarrApiAccess::$user->login);
			}
			$target = $status === 'signed' ? Propal::STATUS_SIGNED : Propal::STATUS_NOTSIGNED;
			$note = isset($data['note_private']) ? (string) $data['note_private'] : '';
			if ($proposal->closeProposal(DolibarrApiAccess::$user, $target, $note) < 0) {
				throw new RestException(500, 'Error closing proposal', array_merge(array($proposal->error), $proposal->errors));
			}
			$proposal->fetch($proposal->id);
			$proposal->fetch_lines();
			return $this->serializer->serializeProposal($proposal);
		});
	}

	/**
	 * Convert a proposal to an invoice.
	 *
	 * @param int $id Proposal rowid
	 * @return array<string,mixed> Serialized invoice
	 *
	 * @url POST v1/proposals/{id}/create-invoice
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Proposal not found
	 * @throws RestException 409 Proposal is already billed
	 * @throws RestException 500 Conversion failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/proposals/{id}/create-invoice",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Convert a proposal to an invoice",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=201, description="Serialized invoice", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Proposal not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Proposal is already billed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Conversion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postProposalCreateInvoice($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('propal', 'lire') || !DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		return $this->idempotentPost('v1/proposals/'.((int) $id).'/create-invoice', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$proposal = new Propal($this->db);
			if ($proposal->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Proposal with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('propal', $proposal->id)) {
				throw new RestException(403, 'Access not allowed on proposal for login '.DolibarrApiAccess::$user->login);
			}
			if ((int) $proposal->statut === Propal::STATUS_BILLED) {
				throw new RestException(409, 'Proposal is already billed');
			}
			$proposal->fetch_lines();

			$invoice = new Facture($this->db);
			$invoice->socid = (int) $proposal->socid;
			$invoice->date = !empty($proposal->date) ? $proposal->date : dol_now();
			$invoice->ref_client = (string) $proposal->ref_client;
			$invoice->ref_ext = (string) $proposal->ref_ext;
			$invoice->note_public = (string) $proposal->note_public;
			$invoice->fk_project = (int) $proposal->fk_project;
			$invoice->cond_reglement_id = (int) $proposal->cond_reglement_id;
			$invoice->mode_reglement_id = (int) $proposal->mode_reglement_id;
			$invoice->fk_account = (int) $proposal->fk_account;
			$invoice->multicurrency_code = (string) $proposal->multicurrency_code;
			$invoice->multicurrency_tx = (float) $proposal->multicurrency_tx;
			$invoice->context['caller'] = 'restplus';

			$this->db->begin();
			if ($invoice->create(DolibarrApiAccess::$user) < 0) {
				$this->db->rollback();
				throw new RestException(500, 'Error creating invoice', array_merge(array($invoice->error), $invoice->errors));
			}
			foreach ((array) $proposal->lines as $index => $line) {
				$lineData = array(
					'desc' => (string) $line->desc,
					'label' => (string) $line->label,
					'subprice' => (float) $line->subprice,
					'qty' => (float) $line->qty,
					'tva_tx' => (float) $line->tva_tx,
					'localtax1_tx' => (float) $line->localtax1_tx,
					'localtax2_tx' => (float) $line->localtax2_tx,
					'fk_product' => (int) $line->fk_product,
					'remise_percent' => (float) $line->remise_percent,
					'date_start' => $line->date_start,
					'date_end' => $line->date_end,
					'info_bits' => (int) $line->info_bits,
					'product_type' => (int) $line->product_type,
					'rang' => (int) $line->rang,
					'special_code' => (int) $line->special_code,
					'fk_parent_line' => (int) $line->fk_parent_line,
					'fk_fournprice' => (int) $line->fk_fournprice,
					'pa_ht' => (float) $line->pa_ht,
					'array_options' => isset($line->array_options) ? $line->array_options : array(),
					'fk_unit' => isset($line->fk_unit) ? $line->fk_unit : null,
				);
				if ($this->addInvoiceLine($invoice, $lineData) < 0) {
					$this->db->rollback();
					throw new RestException(500, 'Error copying line '.$index.' to invoice', array_merge(array($invoice->error), $invoice->errors));
				}
			}
			if ($proposal->classifyBilled(DolibarrApiAccess::$user) < 0) {
				$this->db->rollback();
				throw new RestException(500, 'Error marking proposal as billed', array_merge(array($proposal->error), $proposal->errors));
			}
			$this->db->commit();

			$invoice->fetch($invoice->id);
			$invoice->getLinesArray();
			return $this->serializer->serializeInvoice($invoice);
		}, 201);
	}

	/**
	 * Send a proposal by email.
	 *
	 * @param int $id Proposal rowid
	 * @param array $request_data Optional email, subject and body overrides
	 * @return array<string,mixed> Send result
	 *
	 * @url POST v1/proposals/{id}/send
	 *
	 * @throws RestException 400 No valid recipient email
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Proposal not found
	 * @throws RestException 500 Mail send failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/proposals/{id}/send",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Send a proposal by email",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=false, @OA\JsonContent(type="object",
	 *         @OA\Property(property="email", type="string"),
	 *         @OA\Property(property="subject", type="string"),
	 *         @OA\Property(property="body", type="string")
	 *     )),
	 *     @OA\Response(response=200, description="Send result", @OA\JsonContent(type="object",
	 *         @OA\Property(property="id", type="integer"),
	 *         @OA\Property(property="sent", type="boolean"),
	 *         @OA\Property(property="to", type="string")
	 *     )),
	 *     @OA\Response(response=400, description="No valid recipient email", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Proposal not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Mail send failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postProposalSend($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('propal', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost('v1/proposals/'.((int) $id).'/send', $data, function () use ($id, $data) {
			require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
			$proposal = new Propal($this->db);
			if ($proposal->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Proposal with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('propal', $proposal->id)) {
				throw new RestException(403, 'Access not allowed on proposal for login '.DolibarrApiAccess::$user->login);
			}
			$thirdparty = $this->fetchAccessibleThirdparty((int) $proposal->socid);
			$email = isset($data['email']) ? (string) $data['email'] : '';
			$subject = isset($data['subject']) ? (string) $data['subject'] : 'Proposal '.$proposal->ref;
			$body = isset($data['body']) ? (string) $data['body'] : 'Please find the attached proposal.';
			return $this->sendDocumentByEmail($proposal, $thirdparty, 'PROPAL_SENTBYMAIL', $email, $subject, $body);
		});
	}

	/**
	 * Fetch the invoice a payment is linked to and enforce access on it.
	 *
	 * @param Paiement $payment Payment object already fetched
	 * @return Facture|null First linked invoice, null when the payment has none
	 * @throws RestException 403 When the API user cannot access the invoice
	 */
	private function fetchPaymentInvoice($payment)
	{
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$bills = $payment->getBillsArray();
		if (!is_array($bills) || empty($bills)) {
			return null;
		}
		$invoice = new Facture($this->db);
		if ($invoice->fetch((int) $bills[0]) <= 0) {
			return null;
		}
		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw new RestException(403, 'Access not allowed on payment for login '.DolibarrApiAccess::$user->login);
		}
		return $invoice;
	}

	/**
	 * Attach the invoice allocations to payments before serialization.
	 *
	 * One query reads every allocation of the list, so a paged list does
	 * not pay one query per payment. A payment without allocation gets an
	 * empty array rather than no key.
	 *
	 * @param array<int,object> $payments Paiement instances
	 * @return void
	 */
	private function attachPaymentAllocations(array $payments): void
	{
		$ids = array();
		foreach ($payments as $payment) {
			$ids[] = (int) $payment->id;
		}
		$map = $this->paymentAllocations->fetchForPayments($ids);
		foreach ($payments as $payment) {
			$payment->allocations = $map[(int) $payment->id] ?? array();
		}
	}

	/**
	 * List payments with paging, sorting and on demand embeds.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/payments
	 *
	 * @throws RestException 400 Bad list parameter
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/payments",
	 *     summary="List payments with paging, sorting and on demand embeds",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="thirdparty_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","ref","date","amount"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: invoice, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Paged payment list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Payment")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for a list parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getPaymentList()
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$thirdpartyId = GETPOSTINT('thirdparty_id');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::PAYMENT_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('invoice', 'thirdparty'));

		$sql = 'SELECT t.rowid FROM '.$this->db->prefix().'paiement AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('invoice').')';
		if (DolibarrApiAccess::$user->socid > 0) {
			$sql .= ' AND EXISTS (SELECT 1 FROM '.$this->db->prefix().'paiement_facture pf';
			$sql .= ' INNER JOIN '.$this->db->prefix().'facture f ON f.rowid = pf.fk_facture';
			$sql .= ' WHERE pf.fk_paiement = t.rowid AND f.fk_soc = '.((int) DolibarrApiAccess::$user->socid).')';
		} elseif ($thirdpartyId > 0) {
			$sql .= ' AND EXISTS (SELECT 1 FROM '.$this->db->prefix().'paiement_facture pf';
			$sql .= ' INNER JOIN '.$this->db->prefix().'facture f ON f.rowid = pf.fk_facture';
			$sql .= ' WHERE pf.fk_paiement = t.rowid AND f.fk_soc = '.((int) $thirdpartyId).')';
		}
		if (!DolibarrApiAccess::$user->socid && !DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND EXISTS (SELECT 1 FROM '.$this->db->prefix().'paiement_facture pf';
			$sql .= ' INNER JOIN '.$this->db->prefix().'facture f ON f.rowid = pf.fk_facture';
			$sql .= ' WHERE pf.fk_paiement = t.rowid AND '.getSalesRepresentativeSqlFilter('f.fk_soc', (int) DolibarrApiAccess::$user->id).')';
		}
		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);
		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving payment list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving payment list');
		}
		$payments = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$payment = new Paiement($this->db);
			if ($payment->fetch($obj->rowid) > 0) {
				$payments[] = $payment;
			}
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting payment list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving payment list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		$this->attachPaymentAllocations($payments);
		$data = array();
		foreach ($payments as $payment) {
			$invoice = null;
			$thirdparty = null;
			if (in_array('invoice', $include, true) || in_array('thirdparty', $include, true)) {
				$invoice = $this->fetchPaymentInvoice($payment);
				if ($invoice !== null && in_array('thirdparty', $include, true)) {
					$thirdparty = new Societe($this->db);
					if ($thirdparty->fetch((int) $invoice->socid) <= 0) {
						$thirdparty = null;
					}
				}
			}
			$data[] = $this->serializer->serializePayment(
				$payment,
				in_array('invoice', $include, true) ? $invoice : null,
				$thirdparty
			);
		}

		return array(
			'data' => $data,
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/payments'),
					$this->currentListParams(array('thirdparty_id', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one payment with on demand embeds.
	 *
	 * @param int $id Payment rowid
	 * @return array<string,mixed> Serialized payment
	 *
	 * @url GET v1/payments/{id}
	 *
	 * @throws RestException 400 Bad include value
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Payment not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/payments/{id}",
	 *     summary="Get one payment with on demand embeds",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: invoice, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized payment", @OA\JsonContent(ref="#/components/schemas/Payment")),
	 *     @OA\Response(response=400, description="Bad value for parameter include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Payment not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getPayment($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$payment = new Paiement($this->db);
		if ($payment->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Payment with id='.((int) $id).' not found');
		}
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('invoice', 'thirdparty'));
		$invoice = $this->fetchPaymentInvoice($payment);
		$thirdparty = null;
		if ($invoice !== null && in_array('thirdparty', $include, true)) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch((int) $invoice->socid) <= 0) {
				$thirdparty = null;
			}
		}
		$this->attachPaymentAllocations(array($payment));
		return $this->serializer->serializePayment(
			$payment,
			in_array('invoice', $include, true) ? $invoice : null,
			$thirdparty
		);
	}

	/**
	 * Create a payment linked to an invoice.
	 *
	 * @param array $request_data Payment fields
	 * @return array<string,mixed> Serialized payment
	 *
	 * @url POST v1/payments
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or invoice access denied
	 * @throws RestException 404 Invoice not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/payments",
	 *     summary="Create a payment linked to an invoice",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/PaymentInput")),
	 *     @OA\Response(response=201, description="Serialized payment", @OA\JsonContent(ref="#/components/schemas/Payment")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postPayment($request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_PAYMENT, $data, function () use ($data) {
			return $this->createPayment($data);
		}, 201);
	}

	/**
	 * Build and persist the payment behind postPayment.
	 *
	 * @param array<string,mixed> $data Boundary payload
	 * @return array<string,mixed> Serialized payment
	 */
	private function createPayment(array $data): array
	{
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

		$input = RestplusResourceInput::payment();
		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$header = $input->normalizeHeader($data);
		$invoiceId = (int) $data['invoice_id'];
		$invoice = new Facture($this->db);
		if ($invoice->fetch($invoiceId) <= 0) {
			throw new RestException(404, 'Invoice with id='.$invoiceId.' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
			throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
		}

		$amount = (float) $header['amount'];
		$totalpaid = method_exists($invoice, 'getSommePaiement') ? (float) $invoice->getSommePaiement() : 0.0;
		$totalcreditnotes = method_exists($invoice, 'getSumCreditNotesUsed') ? (float) $invoice->getSumCreditNotesUsed() : 0.0;
		$totaldeposits = method_exists($invoice, 'getSumDepositsUsed') ? (float) $invoice->getSumDepositsUsed() : 0.0;
		$remaining = (float) price2num((float) $invoice->total_ttc - $totalpaid - $totalcreditnotes - $totaldeposits, 'MT');
		if ($amount > $remaining + 0.0001) {
			throw new RestException(400, 'Payment higher than remainder to pay ('.$remaining.')');
		}

		$paymentModeId = (int) $header['payment_mode_id'];
		$paymentCode = (string) dol_getIdFromCode($this->db, $paymentModeId, 'c_paiement', 'id', 'code', 1);
		if ($paymentCode === '') {
			throw new RestException(400, 'Unknown payment_mode_id '.$paymentModeId);
		}
		$accountId = isset($header['account_id']) ? (int) $header['account_id'] : 0;
		if (isModEnabled('bank') && $accountId <= 0) {
			throw new RestException(400, "Field 'account_id' is mandatory when the bank module is enabled");
		}

		$payment = new Paiement($this->db);
		$payment->datepaye = isset($header['date']) ? (int) $header['date'] : dol_now();
		$payment->amounts = array($invoiceId => $amount);
		$payment->multicurrency_amounts = array($invoiceId => $amount);
		$payment->paiementid = $paymentModeId;
		$payment->paiementcode = $paymentCode;
		$payment->fk_account = $accountId;
		$payment->num_payment = isset($header['num_payment']) ? (string) $header['num_payment'] : '';
		$payment->note_private = isset($header['note_private']) ? (string) $header['note_private'] : '';
		$payment->ref_ext = isset($header['ref_ext']) ? (string) $header['ref_ext'] : '';
		$payment->ext_payment_id = isset($header['ext_payment_id']) ? (string) $header['ext_payment_id'] : '';
		$payment->ext_payment_site = isset($header['ext_payment_site']) ? (string) $header['ext_payment_site'] : '';
		$closePaid = array_key_exists('close_paid_invoices', $header) ? (int) $header['close_paid_invoices'] : 1;

		$this->db->begin();
		$paymentId = $payment->create(DolibarrApiAccess::$user, $closePaid);
		if ($paymentId < 0) {
			$this->db->rollback();
			throw new RestException(400, 'Payment error : '.$payment->errorsToString());
		}
		if (isModEnabled('bank') && $accountId > 0) {
			$result = $payment->addPaymentToBank(DolibarrApiAccess::$user, 'payment', '(CustomerInvoicePayment)', $accountId, '', '');
			if ($result < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Add payment to bank error : '.$payment->errorsToString());
			}
		}
		$this->db->commit();

		$payment->fetch($payment->id);
		$invoice->fetch($invoice->id);
		$this->attachPaymentAllocations(array($payment));
		return $this->serializer->serializePayment($payment, $invoice);
	}

	/**
	 * Update a payment.
	 *
	 * @param int $id Payment rowid
	 * @param array $request_data Partial payment fields
	 * @return array<string,mixed> Serialized payment
	 *
	 * @url PUT v1/payments/{id}
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Payment not found
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/payments/{id}",
	 *     summary="Update a payment date, number, bank account or note",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/PaymentUpdateInput")),
	 *     @OA\Response(response=200, description="Serialized payment", @OA\JsonContent(ref="#/components/schemas/Payment")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Payment not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putPayment($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';

		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::paymentUpdate();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$payment = new Paiement($this->db);
		if ($payment->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Payment with id='.((int) $id).' not found');
		}
		$this->fetchPaymentInvoice($payment);
		$header = $input->normalizeHeader($data);

		$this->db->begin();
		if (array_key_exists('date', $header) && $payment->update_date((int) $header['date']) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating payment date: '.$payment->error);
		}
		if (array_key_exists('num_payment', $header) && $payment->update_num((string) $header['num_payment']) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating payment number: '.$payment->error);
		}
		if (array_key_exists('account_id', $header) && $payment->update_fk_bank((int) $header['account_id']) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating payment bank account: '.$payment->error);
		}
		if (array_key_exists('note_private', $header)) {
			$sql = 'UPDATE '.$this->db->prefix().'paiement SET note = \''.$this->db->escape((string) $header['note_private']).'\'';
			$sql .= ' WHERE rowid = '.((int) $payment->id);
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				throw new RestException(500, 'Error updating payment note');
			}
		}
		if ($payment->call_trigger('PAYMENT_CUSTOMER_MODIFY', DolibarrApiAccess::$user) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating payment: '.$payment->error);
		}
		$this->db->commit();

		$payment->fetch($payment->id);
		$this->attachPaymentAllocations(array($payment));
		return $this->serializer->serializePayment($payment, $this->fetchPaymentInvoice($payment));
	}

	/**
	 * Delete a payment.
	 *
	 * @param int $id Payment rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/payments/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Payment not found
	 * @throws RestException 409 Payment is linked to a closed invoice
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/payments/{id}",
	 *     summary="Delete a payment",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Payment not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Payment is linked to a closed invoice", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deletePayment($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		$payment = new Paiement($this->db);
		if ($payment->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Payment with id='.((int) $id).' not found');
		}
		$this->fetchPaymentInvoice($payment);
		$result = $payment->delete(DolibarrApiAccess::$user);
		if ($result < 0) {
			if ($payment->error === 'ErrorDeletePaymentLinkedToAClosedInvoiceNotPossible') {
				throw new RestException(409, 'Payment is linked to a closed invoice and cannot be deleted');
			}
			throw new RestException(500, 'Error deleting payment', array_merge(array($payment->error), $payment->errors));
		}
		return array('id' => (int) $id, 'ref' => $payment->ref, 'deleted' => true);
	}

	/**
	 * Send a payment receipt by email.
	 *
	 * @param int $id Payment rowid
	 * @param array $request_data Optional email, subject and body overrides
	 * @return array<string,mixed> Send result
	 *
	 * @url POST v1/payments/{id}/send
	 *
	 * @throws RestException 400 No valid recipient email
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Payment not found
	 * @throws RestException 500 Mail send failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/payments/{id}/send",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Send a payment receipt by email",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=false, @OA\JsonContent(type="object",
	 *         @OA\Property(property="email", type="string"),
	 *         @OA\Property(property="subject", type="string"),
	 *         @OA\Property(property="body", type="string")
	 *     )),
	 *     @OA\Response(response=200, description="Send result", @OA\JsonContent(type="object",
	 *         @OA\Property(property="id", type="integer"),
	 *         @OA\Property(property="sent", type="boolean"),
	 *         @OA\Property(property="to", type="string")
	 *     )),
	 *     @OA\Response(response=400, description="No valid recipient email", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Payment not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Mail send failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postPaymentSend($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost('v1/payments/'.((int) $id).'/send', $data, function () use ($id, $data) {
			require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
			$payment = new Paiement($this->db);
			if ($payment->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Payment with id='.((int) $id).' not found');
			}
			$invoice = $this->fetchPaymentInvoice($payment);
			if ($invoice === null) {
				throw new RestException(404, 'No invoice is linked to this payment');
			}
			$thirdparty = $this->fetchAccessibleThirdparty((int) $invoice->socid);
			$email = isset($data['email']) ? (string) $data['email'] : '';
			$subject = isset($data['subject']) ? (string) $data['subject'] : 'Payment receipt '.$payment->ref;
			$body = isset($data['body']) ? (string) $data['body'] : 'Please find the details of your payment.';
			return $this->sendDocumentByEmail($payment, $thirdparty, 'PAYMENT_CUSTOMER_SENT', $email, $subject, $body);
		});
	}

	/**
	 * Load the categories linked to a product.
	 *
	 * @param int $productId Product rowid
	 * @return array<int,object> Category rows with id and label properties
	 */
	private function fetchProductCategories(int $productId): array
	{
		$sql = 'SELECT c.rowid AS id, c.label FROM '.$this->db->prefix().'categorie AS c';
		$sql .= ' INNER JOIN '.$this->db->prefix().'categorie_product AS cp ON cp.fk_categorie = c.rowid';
		$sql .= ' WHERE cp.fk_product = '.((int) $productId);
		$sql .= ' ORDER BY c.rowid ASC';
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when fetching product categories: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving product categories');
		}
		$categories = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$categories[] = $obj;
		}
		$this->db->free($resql);
		return $categories;
	}

	/**
	 * Build the stock summary embedded by include=stock.
	 *
	 * @param Product $product Fetched product
	 * @return array<string,mixed>
	 */
	private function productStockSummary(Product $product): array
	{
		return array(
			'stock_reel' => (float) $product->stock_reel,
			'stock_theorique' => isset($product->stock_theorique) ? (float) $product->stock_theorique : null,
			'seuil_stock_alerte' => isset($product->seuil_stock_alerte) ? (float) $product->seuil_stock_alerte : null,
			'desiredstock' => isset($product->desiredstock) ? (float) $product->desiredstock : null,
			'fk_default_warehouse' => isset($product->fk_default_warehouse) ? (int) $product->fk_default_warehouse : null,
		);
	}

	/**
	 * List products with paging, filtering and on demand embeds.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/products
	 *
	 * @throws RestException 400 Bad list parameter
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/products",
	 *     summary="List products with paging, filtering and on demand embeds",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"active","inactive"})),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","ref","label","price","date_creation"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: category, stock", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Paged product list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Product")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for a list parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getProductList()
	{
		if (!DolibarrApiAccess::$user->hasRight('produit', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = $this->getSingleValueParam('status');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::PRODUCT_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('category', 'stock'));

		$sql = 'SELECT t.rowid FROM '.$this->db->prefix().'product AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('product').')';
		$sql .= RestplusListQuery::productStatusSql($status);
		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);
		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving product list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving product list');
		}
		$data = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$product = new Product($this->db);
			if ($product->fetch($obj->rowid) > 0) {
				$categories = in_array('category', $include, true) ? $this->fetchProductCategories((int) $product->id) : null;
				$stock = in_array('stock', $include, true) ? $this->productStockSummary($product) : null;
				$data[] = $this->serializer->serializeProduct($product, $categories, $stock);
			}
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting product list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving product list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $data,
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/products'),
					$this->currentListParams(array('status', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one product with on demand embeds.
	 *
	 * @param int $id Product rowid
	 * @return array<string,mixed> Serialized product
	 *
	 * @url GET v1/products/{id}
	 *
	 * @throws RestException 400 Bad include value
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Product not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/products/{id}",
	 *     summary="Get one product with on demand embeds",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: category, stock", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized product", @OA\JsonContent(ref="#/components/schemas/Product")),
	 *     @OA\Response(response=400, description="Bad value for parameter include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Product not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getProduct($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('produit', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$product = new Product($this->db);
		if ($product->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Product with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('product', $product->id)) {
			throw new RestException(403, 'Access not allowed on product for login '.DolibarrApiAccess::$user->login);
		}
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('category', 'stock'));
		$categories = in_array('category', $include, true) ? $this->fetchProductCategories((int) $product->id) : null;
		$stock = in_array('stock', $include, true) ? $this->productStockSummary($product) : null;
		return $this->serializer->serializeProduct($product, $categories, $stock);
	}

	/**
	 * Create a product.
	 *
	 * @param array $request_data Product fields
	 * @return array<string,mixed> Serialized product
	 *
	 * @url POST v1/products
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/products",
	 *     summary="Create a product",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ProductInput")),
	 *     @OA\Response(response=201, description="Serialized product", @OA\JsonContent(ref="#/components/schemas/Product")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postProduct($request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('produit', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_PRODUCT, $data, function () use ($data) {
			return $this->createProduct($data);
		}, 201);
	}

	/**
	 * @param array<string,mixed> $data Validated payload
	 * @return array<string,mixed>
	 */
	private function createProduct(array $data): array
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$input = RestplusResourceInput::product();
		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		$product = new Product($this->db);
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				$product->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $product);
			}
			$product->$field = $value;
		}
		if ($product->create(DolibarrApiAccess::$user) < 0) {
			throw new RestException(500, 'Error creating product', array_merge(array($product->error), $product->errors));
		}
		$product->fetch($product->id);
		return $this->serializer->serializeProduct($product);
	}

	/**
	 * Update a product.
	 *
	 * @param int $id Product rowid
	 * @param array $request_data Partial product fields
	 * @return array<string,mixed> Serialized product
	 *
	 * @url PUT v1/products/{id}
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Product not found
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/products/{id}",
	 *     summary="Update a product",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ProductInput")),
	 *     @OA\Response(response=200, description="Serialized product", @OA\JsonContent(ref="#/components/schemas/Product")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Product not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putProduct($id, $request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('produit', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::product();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$product = new Product($this->db);
		if ($product->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Product with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('product', $product->id)) {
			throw new RestException(403, 'Access not allowed on product for login '.DolibarrApiAccess::$user->login);
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$header = $input->normalizeHeader($data);
		$priceTouched = false;
		foreach ($header as $field => $value) {
			if ($field === 'caller') {
				$product->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $product);
			}
			if (in_array($field, array('price', 'price_ttc', 'price_min', 'price_min_ttc', 'price_base_type', 'tva_tx', 'tva_npr', 'default_vat_code'), true)) {
				$priceTouched = true;
			}
			$product->$field = $value;
		}
		if ($product->update($product->id, DolibarrApiAccess::$user) <= 0) {
			throw new RestException(500, 'Error updating product', array_merge(array($product->error), $product->errors));
		}
		if ($priceTouched) {
			$newprice = $product->price_base_type === 'TTC' ? (float) $product->price_ttc : (float) $product->price;
			$newpricemin = $product->price_base_type === 'TTC' ? (float) $product->price_min_ttc : (float) $product->price_min;
			if ($product->updatePrice($newprice, (string) $product->price_base_type, DolibarrApiAccess::$user, (float) $product->tva_tx, $newpricemin, 0, (int) $product->tva_npr, 0, 0, array(), (string) $product->default_vat_code) < 0) {
				throw new RestException(500, 'Error updating product price', array_merge(array($product->error), $product->errors));
			}
		}
		$product->fetch($product->id);
		return $this->serializer->serializeProduct($product);
	}

	/**
	 * Delete a product.
	 *
	 * @param int $id Product rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/products/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Product not found
	 * @throws RestException 409 Product is used
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/products/{id}",
	 *     summary="Delete a product",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Product not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Product is used", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteProduct($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('produit', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$product = new Product($this->db);
		if ($product->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Product with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('product', $product->id)) {
			throw new RestException(403, 'Access not allowed on product for login '.DolibarrApiAccess::$user->login);
		}
		global $user;
		$user = DolibarrApiAccess::$user;
		$result = $product->delete(DolibarrApiAccess::$user);
		if ($result == 0) {
			throw new RestException(409, 'Product is used and cannot be deleted');
		}
		if ($result < 0) {
			throw new RestException(500, 'Error deleting product', array_merge(array($product->error), $product->errors));
		}
		return array('id' => (int) $id, 'ref' => $product->ref, 'deleted' => true);
	}

	/**
	 * Convert a major unit amount to integer minor units.
	 *
	 * @param mixed $value Major units amount
	 * @return int Integer minor units
	 */
	private function toMinorUnits(mixed $value): int
	{
		return (int) str_replace('.', '', number_format((float) $value, 2, '.', ''));
	}

	/**
	 * Create a thirdparty.
	 *
	 * @param array $request_data Thirdparty fields
	 * @return array<string,mixed> Complete serialized thirdparty, echoing what the provider stored
	 *
	 * @url POST v1/thirdparties
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed or unknown country_code
	 * @throws RestException 403 Rights missing
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/thirdparties",
	 *     summary="Create a thirdparty",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ThirdpartyInput")),
	 *     @OA\Response(response=201, description="Complete serialized thirdparty, echoing what the provider stored", @OA\JsonContent(ref="#/components/schemas/Thirdparty")),
	 *     @OA\Response(response=400, description="Validation failed or unknown country_code", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postThirdparty($request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('societe', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_THIRDPARTY, $data, function () use ($data) {
			return $this->createThirdparty($data);
		}, 201);
	}

	/**
	 * @param array<string,mixed> $data Validated payload
	 * @return array<string,mixed>
	 */
	private function createThirdparty(array $data): array
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$input = RestplusResourceInput::thirdparty();
		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		if (isset($data['country_code'])) {
			// Core resolves the code itself on recent versions only. Resolve here
			// so every supported version stores the same country_id. The code
			// leaves the payload before the property loop because llx_societe
			// has no such column.
			if (!isset($data['country_id'])) {
				$countryId = (int) dol_getIdFromCode($this->db, (string) $data['country_code'], 'c_country', 'code', 'rowid');
				if ($countryId <= 0) {
					throw new RestException(400, 'Unknown country_code');
				}
				$data['country_id'] = $countryId;
			}
			unset($data['country_code']);
		}
		$thirdparty = new Societe($this->db);
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				$thirdparty->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $thirdparty);
			}
			$thirdparty->$field = $value;
			if ($field === 'nom') {
				// Societe::create reads name first, so both twins must carry the new value.
				$thirdparty->name = $value;
			}
		}
		if ($thirdparty->create(DolibarrApiAccess::$user) < 0) {
			throw new RestException(500, 'Error creating thirdparty', array_merge(array($thirdparty->error), $thirdparty->errors));
		}
		$thirdparty->fetch($thirdparty->id);
		return $this->serializer->serializeThirdparty($thirdparty);
	}

	/**
	 * Update a thirdparty.
	 *
	 * @param int $id Thirdparty rowid
	 * @param array $request_data Partial thirdparty fields
	 * @return array<string,mixed> Complete serialized thirdparty, echoing what the provider stored
	 *
	 * @url PUT v1/thirdparties/{id}
	 *
	 * @throws RestException 400 Validation failed or unknown country_code
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/thirdparties/{id}",
	 *     summary="Update a thirdparty",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ThirdpartyInput")),
	 *     @OA\Response(response=200, description="Complete serialized thirdparty, echoing what the provider stored", @OA\JsonContent(ref="#/components/schemas/Thirdparty")),
	 *     @OA\Response(response=400, description="Validation failed or unknown country_code", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putThirdparty($id, $request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('societe', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::thirdparty();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$thirdparty = new Societe($this->db);
		if ($thirdparty->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Thirdparty with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('societe', $thirdparty->id)) {
			throw new RestException(403, 'Access not allowed on thirdparty for login '.DolibarrApiAccess::$user->login);
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		if (isset($data['country_code'])) {
			// Core resolves the code itself on recent versions only. Resolve here
			// so every supported version stores the same country_id. The code
			// leaves the payload before the property loop because llx_societe
			// has no such column.
			if (!isset($data['country_id'])) {
				$countryId = (int) dol_getIdFromCode($this->db, (string) $data['country_code'], 'c_country', 'code', 'rowid');
				if ($countryId <= 0) {
					throw new RestException(400, 'Unknown country_code');
				}
				$data['country_id'] = $countryId;
			}
			unset($data['country_code']);
		}
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				$thirdparty->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $thirdparty);
			}
			$thirdparty->$field = $value;
			if ($field === 'nom') {
				// Societe::update reads name first, so both twins must carry the new value.
				$thirdparty->name = $value;
			}
		}
		if ($thirdparty->update($thirdparty->id, DolibarrApiAccess::$user, 1) <= 0) {
			throw new RestException(500, 'Error updating thirdparty', array_merge(array($thirdparty->error), $thirdparty->errors));
		}
		$thirdparty->fetch($thirdparty->id);
		return $this->serializer->serializeThirdparty($thirdparty);
	}

	/**
	 * Delete a thirdparty when it has no invoice or order.
	 *
	 * @param int $id Thirdparty rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/thirdparties/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Thirdparty has invoices or orders
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/thirdparties/{id}",
	 *     summary="Delete a thirdparty when it has no invoice or order",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Thirdparty has invoices or orders", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteThirdparty($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('societe', 'supprimer')) {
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
		$sql = 'SELECT (SELECT COUNT(rowid) FROM '.$this->db->prefix().'facture WHERE fk_soc = '.((int) $id).')';
		$sql .= ' + (SELECT COUNT(rowid) FROM '.$this->db->prefix().'commande WHERE fk_soc = '.((int) $id).') AS total';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when checking thirdparty usage');
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if ($obj && (int) $obj->total > 0) {
			throw new RestException(409, 'Thirdparty has invoices or orders and cannot be deleted');
		}
		if ($thirdparty->delete($thirdparty->id, DolibarrApiAccess::$user, 1) < 0) {
			throw new RestException(500, 'Error deleting thirdparty', array_merge(array($thirdparty->error), $thirdparty->errors));
		}
		return array('id' => (int) $id, 'ref' => (string) $thirdparty->nom, 'deleted' => true);
	}

	/**
	 * Get revenue, outstanding amount and invoice count of a thirdparty.
	 *
	 * @param int $id Thirdparty rowid
	 * @return array<string,mixed> Stats with money in integer minor units
	 *
	 * @url GET v1/thirdparties/{id}/stats
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 503 Database error when computing the stats
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/thirdparties/{id}/stats",
	 *     summary="Get revenue, outstanding amount and invoice count of a thirdparty",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Thirdparty stats", @OA\JsonContent(ref="#/components/schemas/ThirdpartyStats")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getThirdpartyStats($id)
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

		$entitySql = getEntity('invoice');
		$sql = 'SELECT COUNT(rowid) AS invoice_count,';
		$sql .= ' COALESCE(SUM(CASE WHEN fk_statut IN (1,2) THEN total_ht ELSE 0 END), 0) AS revenue,';
		$sql .= ' COALESCE(SUM(CASE WHEN fk_statut = 1 THEN total_ttc ELSE 0 END), 0) AS unpaid_total';
		$sql .= ' FROM '.$this->db->prefix().'facture';
		$sql .= ' WHERE fk_soc = '.((int) $id).' AND entity IN ('.$entitySql.')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when computing thirdparty stats: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when computing thirdparty stats');
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		$sql = 'SELECT COALESCE(SUM(pf.amount), 0) AS paid';
		$sql .= ' FROM '.$this->db->prefix().'paiement_facture pf';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture f ON f.rowid = pf.fk_facture';
		$sql .= ' WHERE f.fk_soc = '.((int) $id).' AND f.entity IN ('.$entitySql.') AND f.fk_statut = 1';
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when computing thirdparty payments: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when computing thirdparty stats');
		}
		$paidObj = $this->db->fetch_object($resql);
		$this->db->free($resql);

		$outstanding = (float) ($obj ? $obj->unpaid_total : 0) - (float) ($paidObj ? $paidObj->paid : 0);
		return array(
			'thirdparty_id' => (int) $id,
			'revenue' => $this->toMinorUnits($obj ? $obj->revenue : 0),
			'outstanding' => $this->toMinorUnits($outstanding),
			'invoice_count' => $obj ? (int) $obj->invoice_count : 0,
		);
	}

	/**
	 * List contacts with paging, filtering and sorting.
	 *
	 * The filters are exact match, so a consumer can search before it
	 * creates. Rights and ownership mirror the core contact list:
	 * external users only see the contacts of their own thirdparty, and
	 * a private contact stays visible to its creator only.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/contacts
	 *
	 * @throws RestException 400 Bad value for parameter ref_ext, email, thirdparty_id, sortfield, sortorder or include
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/contacts",
	 *     summary="List contacts with paging, filtering and sorting",
	 *     description="Exact-match filters ref_ext, email and thirdparty_id, AND-combined. A zero match answers 200 with an empty data array. External users only see the contacts of their own thirdparty.",
	 *     @OA\Parameter(name="page", in="query", description="Page index, default 0", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", description="Page size, default 100, max 1000", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="ref_ext", in="query", description="Exact match on external reference after trim", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="email", in="query", description="Exact match on email after trim. Case-insensitive under the default MySQL collations, case-sensitive on PostgreSQL.", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="thirdparty_id", in="query", description="Exact match on the linked thirdparty. Ignored for external users, who only see their own thirdparty.", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","lastname","firstname","email","datec"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Response(response=200, description="Paged contact list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Contact")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for parameter ref_ext, email, thirdparty_id, sortfield, sortorder or include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getContactList()
	{
		if (!DolibarrApiAccess::$user->hasRight('societe', 'contact', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$refExt = $this->getSingleValueParam('ref_ext');
		$email = $this->getSingleValueParam('email');
		// GETPOSTINT would cast an array input instead of rejecting it, so
		// the single value check runs on the raw parameter first.
		$thirdpartyIdParam = $this->getSingleValueParam('thirdparty_id');
		if ($thirdpartyIdParam !== '' && !ctype_digit($thirdpartyIdParam)) {
			throw new RestException(400, 'Bad value for parameter thirdparty_id. Expected an integer');
		}
		$thirdpartyId = (int) $thirdpartyIdParam;
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::CONTACT_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array());

		$sql = 'SELECT t.rowid';
		$sql .= ' FROM '.$this->db->prefix().'socpeople AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('socpeople').')';
		// A private contact is only visible to the user that created it, like the core list.
		$sql .= ' AND (t.priv = 0 OR t.fk_user_creat = '.((int) DolibarrApiAccess::$user->id).')';
		if (DolibarrApiAccess::$user->socid > 0) {
			// External users only see the contacts of their own thirdparty.
			$sql .= ' AND t.fk_soc = '.((int) DolibarrApiAccess::$user->socid);
		} elseif ($thirdpartyId > 0) {
			$sql .= ' AND t.fk_soc = '.((int) $thirdpartyId);
		}
		if (!DolibarrApiAccess::$user->socid && !DolibarrApiAccess::$user->hasRight('societe', 'client', 'voir')) {
			$sql .= ' AND '.getSalesRepresentativeSqlFilter('t.fk_soc', (int) DolibarrApiAccess::$user->id);
		}
		$sql .= RestplusListQuery::contactFilterSql('ref_ext', $refExt, $this->db->escape(...));
		$sql .= RestplusListQuery::contactFilterSql('email', $email, $this->db->escape(...));

		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);

		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving contact list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving contact list');
		}

		$contacts = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$contact = new Contact($this->db);
			if ($contact->fetch($obj->rowid) > 0) {
				$contacts[] = $contact;
			}
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting contact list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving contact list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeContactList($contacts),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/contacts'),
					$this->currentListParams(array('ref_ext', 'email', 'thirdparty_id', 'sortfield', 'sortorder', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one contact.
	 *
	 * @param int $id Contact rowid
	 * @return array<string,mixed> Serialized contact resource
	 *
	 * @url GET v1/contacts/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied on the contact
	 * @throws RestException 404 Contact not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/contacts/{id}",
	 *     summary="Get one contact",
	 *     @OA\Parameter(name="id", in="path", required=true, description="Contact rowid", @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized contact", @OA\JsonContent(ref="#/components/schemas/Contact")),
	 *     @OA\Response(response=403, description="Rights missing or access denied on the contact", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Contact not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getContact($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('societe', 'contact', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}

		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';

		$contact = new Contact($this->db);
		if ($contact->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Contact with id='.((int) $id).' not found');
		}
		// The socpeople&societe share key makes core check the entity and
		// the thirdparty ownership, including for external users.
		if (!DolibarrApi::_checkAccessToResource('contact', $contact->id, 'socpeople&societe')) {
			throw new RestException(403, 'Access not allowed on contact for login '.DolibarrApiAccess::$user->login);
		}

		return $this->serializer->serializeContact($contact);
	}

	/**
	 * Create a contact.
	 *
	 * An Idempotency-Key header makes the create safe to retry, with the
	 * same replay, mismatch and concurrent semantics as the other creates.
	 * Any supplied socid is validated against the thirdparties visible to
	 * the caller, so the create cannot write across entities.
	 *
	 * @param array $request_data Contact fields
	 * @return array<string,mixed> Serialized contact
	 *
	 * @url POST v1/contacts
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or thirdparty access denied
	 * @throws RestException 404 Thirdparty not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/contacts",
	 *     summary="Create a contact",
	 *     description="lastname is mandatory. Any supplied socid is validated against the thirdparties visible to the caller. An external user creates contacts of its own thirdparty only. Honors the Idempotency-Key header.",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ContactInput")),
	 *     @OA\Response(response=201, description="Serialized contact", @OA\JsonContent(ref="#/components/schemas/Contact")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or thirdparty access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postContact($request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('societe', 'contact', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_CONTACT, $data, function () use ($data) {
			return $this->createContact($data);
		}, 201);
	}

	/**
	 * @param array<string,mixed> $data Validated payload
	 * @return array<string,mixed>
	 */
	private function createContact(array $data): array
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		$input = RestplusResourceInput::contact();
		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		// An external user creates contacts of its own thirdparty only, so
		// the link is forced when the payload omits it, like the core create.
		if (DolibarrApiAccess::$user->socid > 0 && empty($data['socid'])) {
			$data['socid'] = DolibarrApiAccess::$user->socid;
		}
		if (!empty($data['socid'])) {
			$this->fetchAccessibleThirdparty((int) $data['socid']);
		}
		$contact = new Contact($this->db);
		foreach ($input->normalizeHeader($data) as $field => $value) {
			if ($field === 'caller') {
				$contact->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $contact);
			}
			$contact->$field = $value;
		}
		if ($contact->create(DolibarrApiAccess::$user) < 0) {
			throw new RestException(500, 'Error creating contact', array_merge(array($contact->error), $contact->errors));
		}
		$contact->fetch($contact->id);
		return $this->serializer->serializeContact($contact);
	}

	/**
	 * Update a contact.
	 *
	 * The socid rules mirror the core update: 0 leaves the link untouched,
	 * -1 detaches the contact, and any other value must resolve to a
	 * thirdparty visible to the caller. An external user can neither
	 * detach nor move a contact away from its own thirdparty.
	 *
	 * @param int $id Contact rowid
	 * @param array $request_data Partial contact fields
	 * @return array<string,mixed> Serialized contact
	 *
	 * @url PUT v1/contacts/{id}
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Contact or thirdparty not found
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/contacts/{id}",
	 *     summary="Update a contact",
	 *     description="socid follows the core rules: 0 keeps the link, -1 detaches the contact, any other value must be a thirdparty visible to the caller.",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ContactInput")),
	 *     @OA\Response(response=200, description="Serialized contact", @OA\JsonContent(ref="#/components/schemas/Contact")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Contact or thirdparty not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putContact($id, $request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('societe', 'contact', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';

		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::contact();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$contact = new Contact($this->db);
		if ($contact->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Contact with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('contact', $contact->id, 'socpeople&societe')) {
			throw new RestException(403, 'Access not allowed on contact for login '.DolibarrApiAccess::$user->login);
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		$header = $input->normalizeHeader($data);
		if (array_key_exists('socid', $header)) {
			$newSocid = (int) $header['socid'];
			if ($newSocid === 0) {
				// A zero socid is ignored, so a missing value never detaches.
				unset($header['socid']);
			} elseif ($newSocid === -1) {
				if (DolibarrApiAccess::$user->socid > 0) {
					throw new RestException(403, 'An external user cannot detach a contact from its own thirdparty');
				}
				// Contact::update stores a NULL fk_soc when socid is -1.
				$contact->socid = -1;
				unset($header['socid']);
			} else {
				if (DolibarrApiAccess::$user->socid > 0 && $newSocid !== (int) DolibarrApiAccess::$user->socid) {
					throw new RestException(403, 'An external user cannot move a contact away from its own thirdparty');
				}
				$this->fetchAccessibleThirdparty($newSocid);
			}
		}
		foreach ($header as $field => $value) {
			if ($field === 'caller') {
				$contact->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $contact);
			}
			$contact->$field = $value;
		}
		if ($contact->update($contact->id, DolibarrApiAccess::$user) <= 0) {
			throw new RestException(500, 'Error updating contact', array_merge(array($contact->error), $contact->errors));
		}
		$contact->fetch($contact->id);
		return $this->serializer->serializeContact($contact);
	}

	/**
	 * Delete a contact.
	 *
	 * @param int $id Contact rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/contacts/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Contact not found
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/contacts/{id}",
	 *     summary="Delete a contact",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing or access denied", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Contact not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteContact($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('societe', 'contact', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		$contact = new Contact($this->db);
		if ($contact->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Contact with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('contact', $contact->id, 'socpeople&societe')) {
			throw new RestException(403, 'Access not allowed on contact for login '.DolibarrApiAccess::$user->login);
		}
		if ($contact->delete(DolibarrApiAccess::$user) < 0) {
			throw new RestException(500, 'Error deleting contact', array_merge(array($contact->error), $contact->errors));
		}
		return array('id' => (int) $id, 'ref' => (string) $contact->lastname, 'deleted' => true);
	}

	/**
	 * Clone an invoice as a new draft.
	 *
	 * @param int $id Source invoice rowid
	 * @param array $request_data Optional socid and date overrides
	 * @return array<string,mixed> Serialized clone
	 *
	 * @url POST v1/invoices/{id}/clone
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Invoice not found
	 * @throws RestException 500 Clone failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/invoices/{id}/clone",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Clone an invoice as a new draft",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=false, @OA\JsonContent(type="object",
	 *         @OA\Property(property="socid", type="integer"),
	 *         @OA\Property(property="date", type="string")
	 *     )),
	 *     @OA\Response(response=201, description="Serialized cloned invoice", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Clone failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postInvoiceClone($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost('v1/invoices/'.((int) $id).'/clone', $data, function () use ($id, $data) {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$source = new Facture($this->db);
			if ($source->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('facture', $source->id)) {
				throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
			}
			$clone = new Facture($this->db);
			if (isset($data['socid'])) {
				$this->fetchAccessibleThirdparty((int) $data['socid']);
				$clone->socid = (int) $data['socid'];
			}
			if (isset($data['date'])) {
				$date = RestplusDateNormalizer::fromInput($data['date']);
				if ($date === null) {
					throw new RestException(400, "Field 'date' must be a date");
				}
				$clone->date = $date;
			}
			$newId = $clone->createFromClone(DolibarrApiAccess::$user, (int) $id);
			if ($newId < 0) {
				throw new RestException(500, 'Error cloning invoice', array_merge(array($clone->error), $clone->errors));
			}
			$clone->fetch($newId);
			$clone->getLinesArray();
			return $this->serializer->serializeInvoice($clone);
		}, 201);
	}

	/**
	 * Validate an invoice.
	 *
	 * @param int $id Invoice rowid
	 * @return array<string,mixed> Serialized invoice
	 *
	 * @url POST v1/invoices/{id}/validate
	 *
	 * @throws RestException 400 Validation refused
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Invoice not found
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/invoices/{id}/validate",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Validate an invoice",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized invoice", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=400, description="Validation refused", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postInvoiceValidate($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		return $this->idempotentPost('v1/invoices/'.((int) $id).'/validate', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$invoice = new Facture($this->db);
			if ($invoice->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
				throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
			}
			$result = $invoice->validate(DolibarrApiAccess::$user);
			if ($result < 0) {
				throw new RestException(400, 'Error validating invoice. '.$invoice->errorsToString());
			}
			$invoice->fetch($invoice->id);
			$invoice->getLinesArray();
			return $this->serializer->serializeInvoice($invoice);
		});
	}

	/**
	 * Send an invoice by email.
	 *
	 * @param int $id Invoice rowid
	 * @param array $request_data Optional email, subject and body overrides
	 * @return array<string,mixed> Send result
	 *
	 * @url POST v1/invoices/{id}/send
	 *
	 * @throws RestException 400 No valid recipient email
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Invoice not found
	 * @throws RestException 500 Mail send failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/invoices/{id}/send",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Send an invoice by email",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=false, @OA\JsonContent(type="object",
	 *         @OA\Property(property="email", type="string"),
	 *         @OA\Property(property="subject", type="string"),
	 *         @OA\Property(property="body", type="string")
	 *     )),
	 *     @OA\Response(response=200, description="Send result", @OA\JsonContent(type="object",
	 *         @OA\Property(property="id", type="integer"),
	 *         @OA\Property(property="sent", type="boolean"),
	 *         @OA\Property(property="to", type="string")
	 *     )),
	 *     @OA\Response(response=400, description="No valid recipient email", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Mail send failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postInvoiceSend($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost('v1/invoices/'.((int) $id).'/send', $data, function () use ($id, $data) {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$invoice = new Facture($this->db);
			if ($invoice->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
				throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
			}
			$thirdparty = $this->fetchAccessibleThirdparty((int) $invoice->socid);
			$email = isset($data['email']) ? (string) $data['email'] : '';
			$subject = isset($data['subject']) ? (string) $data['subject'] : 'Invoice '.$invoice->ref;
			$body = isset($data['body']) ? (string) $data['body'] : 'Please find the attached invoice.';
			return $this->sendDocumentByEmail($invoice, $thirdparty, 'BILL_SENTBYMAIL', $email, $subject, $body);
		});
	}

	/**
	 * Set an invoice status.
	 *
	 * @param int $id Invoice rowid
	 * @param array $request_data Status name
	 * @return array<string,mixed> Serialized invoice
	 *
	 * @url POST v1/invoices/{id}/status
	 *
	 * @throws RestException 400 Invalid status or transition refused
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Invoice not found
	 * @throws RestException 500 Status change failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/invoices/{id}/status",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Set an invoice status",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(type="object",
	 *         required={"status"},
	 *         @OA\Property(property="status", type="string", enum={"draft","validated","paid","cancelled","unpaid"})
	 *     )),
	 *     @OA\Response(response=200, description="Serialized invoice", @OA\JsonContent(ref="#/components/schemas/Invoice")),
	 *     @OA\Response(response=400, description="Invalid status or transition refused", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Status change failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postInvoiceStatus($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		$status = isset($data['status']) ? strtolower(trim((string) $data['status'])) : '';
		$allowed = array('draft', 'validated', 'paid', 'cancelled', 'unpaid');
		if (!in_array($status, $allowed, true)) {
			throw new RestException(400, "Field 'status' must be one of: ".implode(', ', $allowed));
		}
		return $this->idempotentPost('v1/invoices/'.((int) $id).'/status', $data, function () use ($id, $status) {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$invoice = new Facture($this->db);
			if ($invoice->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
				throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
			}
			$user = DolibarrApiAccess::$user;
			switch ($status) {
				case 'paid':
					$result = $invoice->setPaid($user);
					break;
				case 'cancelled':
					$result = $invoice->setCanceled($user);
					break;
				case 'draft':
					$result = $invoice->setDraft($user);
					break;
				case 'validated':
					$result = $invoice->validate($user);
					break;
				default:
					$result = $invoice->setUnpaid($user);
					break;
			}
			if ($result < 0) {
				throw new RestException(400, 'Error changing invoice status. '.$invoice->errorsToString());
			}
			$invoice->fetch($invoice->id);
			$invoice->getLinesArray();
			return $this->serializer->serializeInvoice($invoice);
		});
	}

	/**
	 * Convert an invoice to a proposal.
	 *
	 * @param int $id Invoice rowid
	 * @return array<string,mixed> Serialized proposal
	 *
	 * @url POST v1/invoices/{id}/convert-to-estimate
	 * @status 201
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Invoice not found
	 * @throws RestException 500 Conversion failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/invoices/{id}/convert-to-estimate",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Convert an invoice to a proposal",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=201, description="Serialized proposal", @OA\JsonContent(ref="#/components/schemas/Proposal")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Conversion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postInvoiceConvertToEstimate($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'lire') || !DolibarrApiAccess::$user->hasRight('propal', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		return $this->idempotentPost('v1/invoices/'.((int) $id).'/convert-to-estimate', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
			$invoice = new Facture($this->db);
			if ($invoice->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Invoice with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('facture', $invoice->id)) {
				throw new RestException(403, 'Access not allowed on invoice for login '.DolibarrApiAccess::$user->login);
			}
			$invoice->getLinesArray();

			$proposal = new Propal($this->db);
			$proposal->socid = (int) $invoice->socid;
			$proposal->date = !empty($invoice->date) ? $invoice->date : dol_now();
			$proposal->datep = $proposal->date;
			$proposal->ref_client = (string) $invoice->ref_client;
			$proposal->note_public = (string) $invoice->note_public;
			$proposal->fk_project = (int) $invoice->fk_project;
			$proposal->cond_reglement_id = (int) $invoice->cond_reglement_id;
			$proposal->mode_reglement_id = (int) $invoice->mode_reglement_id;
			$proposal->multicurrency_code = (string) $invoice->multicurrency_code;
			$proposal->multicurrency_tx = (float) $invoice->multicurrency_tx;
			$proposal->context['caller'] = 'restplus';

			$this->db->begin();
			if ($proposal->create(DolibarrApiAccess::$user) < 0) {
				$this->db->rollback();
				throw new RestException(500, 'Error creating proposal', array_merge(array($proposal->error), $proposal->errors));
			}
			foreach ((array) $invoice->lines as $index => $line) {
				$lineData = array(
					'desc' => (string) $line->desc,
					'label' => isset($line->label) ? (string) $line->label : '',
					'subprice' => (float) $line->subprice,
					'qty' => (float) $line->qty,
					'tva_tx' => (float) $line->tva_tx,
					'localtax1_tx' => (float) $line->localtax1_tx,
					'localtax2_tx' => (float) $line->localtax2_tx,
					'fk_product' => (int) $line->fk_product,
					'remise_percent' => (float) $line->remise_percent,
					'date_start' => $line->date_start,
					'date_end' => $line->date_end,
					'info_bits' => (int) $line->info_bits,
					'product_type' => (int) $line->product_type,
					'rang' => (int) $line->rang,
					'special_code' => (int) $line->special_code,
					'fk_parent_line' => (int) $line->fk_parent_line,
					'fk_fournprice' => (int) $line->fk_fournprice,
					'pa_ht' => (float) $line->pa_ht,
					'array_options' => isset($line->array_options) ? $line->array_options : array(),
					'fk_unit' => isset($line->fk_unit) ? $line->fk_unit : null,
				);
				if ($this->addProposalLine($proposal, $lineData) < 0) {
					$this->db->rollback();
					throw new RestException(500, 'Error copying line '.$index.' to proposal', array_merge(array($proposal->error), $proposal->errors));
				}
			}
			$this->db->commit();
			$proposal->fetch($proposal->id);
			$proposal->fetch_lines();
			return $this->serializer->serializeProposal($proposal);
		}, 201);
	}

	/**
	 * Register a payment on an invoice.
	 *
	 * @param int $id Invoice rowid
	 * @param array $request_data Payment fields
	 * @return array<string,mixed> Serialized payment
	 *
	 * @url POST v1/invoices/{id}/register-payment
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Invoice not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/invoices/{id}/register-payment",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Register a payment on an invoice",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/PaymentInput")),
	 *     @OA\Response(response=201, description="Serialized payment", @OA\JsonContent(ref="#/components/schemas/Payment")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Invoice not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postInvoiceRegisterPayment($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('facture', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		$data['invoice_id'] = (int) $id;
		return $this->idempotentPost('v1/invoices/'.((int) $id).'/register-payment', $data, function () use ($data) {
			return $this->createPayment($data);
		}, 201);
	}

	/**
	 * List expense reports with paging, filtering and on demand embeds.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/expenses
	 *
	 * @throws RestException 400 Bad list parameter
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/expenses",
	 *     summary="List expense reports with paging, filtering and on demand embeds",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"draft","validated","approved","paid","refused","canceled"})),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","ref","date_debut","total_ttc"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Paged expense report list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/Expense")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for a list parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getExpenseList()
	{
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';

		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$status = $this->getSingleValueParam('status');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::EXPENSE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));

		$sql = 'SELECT t.rowid FROM '.$this->db->prefix().'expensereport AS t';
		$sql .= ' WHERE t.entity IN ('.getEntity('expensereport').')';
		$sql .= RestplusListQuery::expenseStatusSql($status);
		$sqlTotals = str_replace('SELECT t.rowid', 'SELECT COUNT(t.rowid) as total', $sql);
		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving expense list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving expense list');
		}
		$data = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$expense = new ExpenseReport($this->db);
			if ($expense->fetch($obj->rowid) > 0) {
				if (!in_array('lines', $include, true)) {
					unset($expense->lines);
				}
				$thirdparty = null;
				if (in_array('thirdparty', $include, true) && isset($expense->socid) && (int) $expense->socid > 0) {
					$thirdparty = new Societe($this->db);
					if ($thirdparty->fetch((int) $expense->socid) <= 0) {
						$thirdparty = null;
					}
				}
				$data[] = $this->serializer->serializeExpense($expense, $thirdparty);
			}
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting expense list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving expense list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $data,
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/expenses'),
					$this->currentListParams(array('status', 'sortfield', 'sortorder', 'include', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one expense report with on demand embeds.
	 *
	 * @param int $id Expense report rowid
	 * @return array<string,mixed> Serialized expense report
	 *
	 * @url GET v1/expenses/{id}
	 *
	 * @throws RestException 400 Bad include value
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/expenses/{id}",
	 *     summary="Get one expense report with on demand embeds",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="include", in="query", description="Comma separated embeds: lines, thirdparty", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized expense report", @OA\JsonContent(ref="#/components/schemas/Expense")),
	 *     @OA\Response(response=400, description="Bad value for parameter include", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Expense report not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getExpense($id)
	{
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$expense = new ExpenseReport($this->db);
		if ($expense->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
			throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
		}
		$include = RestplusListQuery::parseInclude($this->getSingleValueParam('include'), array('lines', 'thirdparty'));
		if (!in_array('lines', $include, true)) {
			unset($expense->lines);
		}
		$thirdparty = null;
		if (in_array('thirdparty', $include, true) && isset($expense->socid) && (int) $expense->socid > 0) {
			$thirdparty = new Societe($this->db);
			if ($thirdparty->fetch((int) $expense->socid) <= 0) {
				$thirdparty = null;
			}
		}
		return $this->serializer->serializeExpense($expense, $thirdparty);
	}

	/**
	 * Create an expense report with its lines in one call.
	 *
	 * @param array $request_data Header fields plus an optional lines array
	 * @return array<string,mixed> Serialized expense report
	 *
	 * @url POST v1/expenses
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or user hierarchy denied
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/expenses",
	 *     summary="Create an expense report with its lines in one call",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ExpenseInput")),
	 *     @OA\Response(response=201, description="Serialized expense report", @OA\JsonContent(ref="#/components/schemas/Expense")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postExpense($request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_EXPENSE, $data, function () use ($data) {
			return $this->createExpense($data);
		}, 201);
	}

	/**
	 * @param array<string,mixed> $data Validated payload
	 * @return array<string,mixed>
	 */
	private function createExpense(array $data): array
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
		$input = RestplusResourceInput::expense();
		$errors = $input->collectErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		$header = $input->normalizeHeader($data);
		$userId = isset($header['fk_user_author']) ? (int) $header['fk_user_author'] : (int) DolibarrApiAccess::$user->id;
		if ($userId !== (int) DolibarrApiAccess::$user->id
			&& (!getDolGlobalString('MAIN_USE_ADVANCED_PERMS') || !DolibarrApiAccess::$user->hasRight('expensereport', 'writeall_advance'))
			&& !in_array($userId, (array) DolibarrApiAccess::$user->getAllChildIds(1), true)) {
			throw new RestException(403, 'User '.$userId.' is not in the hierarchy of login '.DolibarrApiAccess::$user->login);
		}

		$expense = new ExpenseReport($this->db);
		foreach ($header as $field => $value) {
			if ($field === 'caller') {
				$expense->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $expense);
			}
			$expense->$field = $value;
		}
		$expense->fk_user_author = $userId;
		if (empty($expense->date_debut)) {
			$expense->date_debut = dol_now();
		}
		if (empty($expense->date_fin)) {
			$expense->date_fin = $expense->date_debut;
		}

		$this->db->begin();
		if ($expense->create(DolibarrApiAccess::$user) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error creating expense report', array_merge(array($expense->error), $expense->errors));
		}
		$lines = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : array();
		foreach ($lines as $index => $lineData) {
			if (!is_array($lineData) || $this->addExpenseLine($expense, $input->normalizeLine($lineData)) < 0) {
				$this->db->rollback();
				throw new RestException(400, 'Unable to insert line '.$index.'. '.$expense->errorsToString());
			}
		}
		$this->db->commit();

		$expense->fetch($expense->id);
		return $this->serializer->serializeExpense($expense);
	}

	/**
	 * Add one validated line to a draft expense report.
	 *
	 * @param ExpenseReport $expense Expense report being built
	 * @param array<string,mixed> $line Normalized line values
	 * @return int Line id or negative value on failure
	 */
	private function addExpenseLine(ExpenseReport $expense, array $line): int
	{
		$qty = isset($line['qty']) ? $line['qty'] : 0;
		$up = isset($line['up']) ? $line['up'] : (isset($line['value_unit']) ? $line['value_unit'] : 0);
		$fkTypeFees = isset($line['fk_c_type_fees']) ? (int) $line['fk_c_type_fees'] : 0;
		$vatrate = isset($line['vatrate']) ? $line['vatrate'] : 0;
		$date = isset($line['date']) ? (int) $line['date'] : '';
		$comments = sanitizeVal(isset($line['comments']) ? (string) $line['comments'] : '', 'restricthtml');
		$fkProject = isset($line['fk_project']) ? (int) $line['fk_project'] : 0;
		$fkTaxCat = isset($line['fk_c_exp_tax_cat']) ? (int) $line['fk_c_exp_tax_cat'] : 0;
		$type = isset($line['type']) ? (int) $line['type'] : 0;
		$fkEcmFiles = isset($line['fk_ecm_files']) ? (int) $line['fk_ecm_files'] : 0;
		return $expense->addline($qty, $up, $fkTypeFees, $vatrate, $date, $comments, $fkProject, $fkTaxCat, $type, $fkEcmFiles);
	}

	/**
	 * Update an expense report header and optionally replace its lines.
	 *
	 * @param int $id Expense report rowid
	 * @param array $request_data Partial header and optional lines
	 * @return array<string,mixed> Serialized expense report
	 *
	 * @url PUT v1/expenses/{id}
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report not found
	 * @throws RestException 409 Expense report is not draft or refused
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/expenses/{id}",
	 *     summary="Update an expense report header and optionally replace its lines",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ExpenseInput")),
	 *     @OA\Response(response=200, description="Serialized expense report", @OA\JsonContent(ref="#/components/schemas/Expense")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Expense report not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Expense report is not draft or refused", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putExpense($id, $request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::expense();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$expense = new ExpenseReport($this->db);
		if ($expense->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
			throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
		}
		if (!in_array((int) $expense->status, array(ExpenseReport::STATUS_DRAFT, ExpenseReport::STATUS_REFUSED), true)) {
			throw new RestException(409, 'Only a draft or refused expense report can be updated');
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}

		$header = $input->normalizeHeader($data);
		foreach ($header as $field => $value) {
			if ($field === 'caller') {
				$expense->context['caller'] = sanitizeVal((string) $value, 'aZ09');
				continue;
			}
			if ($field === 'entity') {
				continue;
			}
			if ($input->headerType($field) === RestplusInvoiceInput::TYPE_STRING) {
				$value = $this->_checkValForAPI($field, $value, $expense);
			}
			$expense->$field = $value;
		}

		$this->db->begin();
		if ($expense->update(DolibarrApiAccess::$user, 1) <= 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating expense report', array_merge(array($expense->error), $expense->errors));
		}
		if (array_key_exists('lines', $data) && is_array($data['lines'])) {
			$expense->fetch_lines();
			foreach ((array) $expense->lines as $oldLine) {
				$lineId = isset($oldLine->id) ? (int) $oldLine->id : (int) $oldLine->rowid;
				if ($expense->deleteLine($lineId, DolibarrApiAccess::$user, 1) < 0) {
					$this->db->rollback();
					throw new RestException(500, 'Error updating expense report lines', array_merge(array($expense->error), $expense->errors));
				}
			}
			foreach ($data['lines'] as $index => $lineData) {
				if (!is_array($lineData) || $this->addExpenseLine($expense, $input->normalizeLine($lineData)) < 0) {
					$this->db->rollback();
					throw new RestException(400, 'Unable to insert line '.$index.'. '.$expense->errorsToString());
				}
			}
		}
		$expense->fetch($expense->id);
		if ($expense->call_trigger('EXPENSE_REPORT_MODIFY', DolibarrApiAccess::$user) < 0) {
			$this->db->rollback();
			throw new RestException(500, 'Error updating expense report', array_merge(array($expense->error), $expense->errors));
		}
		$this->db->commit();

		$expense->fetch($expense->id);
		return $this->serializer->serializeExpense($expense);
	}

	/**
	 * Delete a draft expense report.
	 *
	 * @param int $id Expense report rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/expenses/{id}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report not found
	 * @throws RestException 409 Expense report is not a draft
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/expenses/{id}",
	 *     summary="Delete a draft expense report",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Expense report not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Expense report is not a draft", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteExpense($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'supprimer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
		$expense = new ExpenseReport($this->db);
		if ($expense->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
			throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
		}
		if ((int) $expense->status !== ExpenseReport::STATUS_DRAFT) {
			throw new RestException(409, 'Only a draft expense report can be deleted');
		}
		if ($expense->delete(DolibarrApiAccess::$user) < 0) {
			throw new RestException(500, 'Error deleting expense report', array_merge(array($expense->error), $expense->errors));
		}
		return array('id' => (int) $id, 'ref' => $expense->ref, 'deleted' => true);
	}

	/**
	 * Validate an expense report.
	 *
	 * @param int $id Expense report rowid
	 * @return array<string,mixed> Serialized expense report
	 *
	 * @url POST v1/expenses/{id}/validate
	 *
	 * @throws RestException 400 Validation refused
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report not found
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/expenses/{id}/validate",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Validate an expense report",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized expense report", @OA\JsonContent(ref="#/components/schemas/Expense")),
	 *     @OA\Response(response=400, description="Validation refused", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Expense report not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postExpenseValidate($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		return $this->idempotentPost('v1/expenses/'.((int) $id).'/validate', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
			$expense = new ExpenseReport($this->db);
			if ($expense->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
				throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
			}
			if ($expense->setValidate(DolibarrApiAccess::$user) < 0) {
				throw new RestException(400, 'Error validating expense report. '.$expense->errorsToString());
			}
			$expense->fetch($expense->id);
			return $this->serializer->serializeExpense($expense);
		});
	}

	/**
	 * Approve an expense report.
	 *
	 * @param int $id Expense report rowid
	 * @return array<string,mixed> Serialized expense report
	 *
	 * @url POST v1/expenses/{id}/approve
	 *
	 * @throws RestException 400 Approval refused
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report not found
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/expenses/{id}/approve",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Approve an expense report",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized expense report", @OA\JsonContent(ref="#/components/schemas/Expense")),
	 *     @OA\Response(response=400, description="Approval refused", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Expense report not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postExpenseApprove($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		return $this->idempotentPost('v1/expenses/'.((int) $id).'/approve', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
			$expense = new ExpenseReport($this->db);
			if ($expense->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
				throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
			}
			if ($expense->setApproved(DolibarrApiAccess::$user) < 0) {
				throw new RestException(400, 'Error approving expense report. '.$expense->errorsToString());
			}
			$expense->fetch($expense->id);
			return $this->serializer->serializeExpense($expense);
		});
	}

	/**
	 * Mark an approved expense report as paid.
	 *
	 * @param int $id Expense report rowid
	 * @return array<string,mixed> Serialized expense report
	 *
	 * @url POST v1/expenses/{id}/pay
	 *
	 * @throws RestException 400 Payment refused
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report not found
	 * @throws RestException 409 Expense report is not approved
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/expenses/{id}/pay",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Mark an approved expense report as paid",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized expense report", @OA\JsonContent(ref="#/components/schemas/Expense")),
	 *     @OA\Response(response=400, description="Payment refused", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Expense report not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Expense report is not approved", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postExpensePay($id)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'to_paid')) {
			throw new RestException(403, 'Insufficient rights');
		}
		return $this->idempotentPost('v1/expenses/'.((int) $id).'/pay', array(), function () use ($id) {
			require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
			$expense = new ExpenseReport($this->db);
			if ($expense->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
				throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
			}
			$result = $expense->setPaid($expense->id, DolibarrApiAccess::$user);
			if ($result === 0) {
				throw new RestException(409, 'Expense report is not approved or already paid');
			}
			if ($result < 0) {
				throw new RestException(400, 'Error paying expense report. '.$expense->errorsToString());
			}
			$expense->fetch($expense->id);
			return $this->serializer->serializeExpense($expense);
		});
	}

	/**
	 * Upload a receipt file on an expense report.
	 *
	 * @param int $id Expense report rowid
	 * @param array $request_data Filename and base64 content
	 * @return array<string,mixed> Stored receipt metadata
	 *
	 * @url POST v1/expenses/{id}/receipts
	 * @status 201
	 *
	 * @throws RestException 400 Invalid filename or base64 content
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report not found
	 * @throws RestException 500 Storage failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/expenses/{id}/receipts",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Upload a receipt file on an expense report",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(type="object",
	 *         required={"filename","content_base64"},
	 *         @OA\Property(property="filename", type="string"),
	 *         @OA\Property(property="content_base64", type="string", format="byte")
	 *     )),
	 *     @OA\Response(response=201, description="Stored receipt metadata", @OA\JsonContent(type="object",
	 *         @OA\Property(property="id", type="integer"),
	 *         @OA\Property(property="filename", type="string"),
	 *         @OA\Property(property="size", type="integer")
	 *     )),
	 *     @OA\Response(response=400, description="Invalid receipt content", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Expense report not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Storage failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postExpenseReceipt($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'creer')) {
			throw new RestException(403, 'Insufficient rights');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost('v1/expenses/'.((int) $id).'/receipts', $data, function () use ($id, $data) {
			require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
			$expense = new ExpenseReport($this->db);
			if ($expense->fetch(((int) $id)) <= 0) {
				throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
			}
			if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
				throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
			}
			$filename = isset($data['filename']) ? (string) $data['filename'] : '';
			$content = isset($data['content_base64']) ? (string) $data['content_base64'] : '';
			if ($filename === '' || $content === '') {
				throw new RestException(400, "Fields 'filename' and 'content_base64' are mandatory");
			}
			$stored = RestplusReceiptStore::save((int) $id, $filename, $content);
			return array('id' => (int) $id, 'filename' => $stored['filename'], 'size' => $stored['size']);
		}, 201);
	}

	/**
	 * Download a receipt file as raw bytes.
	 *
	 * @param int $id Expense report rowid
	 * @param string $file Receipt filename
	 * @return void Streams bytes and exits
	 *
	 * @url GET v1/expenses/{id}/receipts/{file}
	 *
	 * @throws RestException 403 Rights missing or access denied
	 * @throws RestException 404 Expense report or receipt not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/expenses/{id}/receipts/{file}",
	 *     summary="Download a receipt file as raw bytes",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="file", in="path", required=true, @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Raw receipt bytes",
	 *         @OA\MediaType(mediaType="application/octet-stream", @OA\Schema(type="string", format="binary"))
	 *     ),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Receipt not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getExpenseReceipt($id, $file)
	{
		if (!DolibarrApiAccess::$user->hasRight('expensereport', 'lire')) {
			throw new RestException(403, 'Insufficient rights');
		}
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
		$expense = new ExpenseReport($this->db);
		if ($expense->fetch(((int) $id)) <= 0) {
			throw new RestException(404, 'Expense report with id='.((int) $id).' not found');
		}
		if (!DolibarrApi::_checkAccessToResource('expensereport', $expense->id)) {
			throw new RestException(403, 'Access not allowed on expense report for login '.DolibarrApiAccess::$user->login);
		}
		$path = RestplusReceiptStore::path((int) $id, (string) $file);
		$filename = basename($path);
		header('Content-Type: '.dol_mimetype($filename));
		header('Content-Disposition: '.RestplusDocumentDownload::buildContentDisposition($filename));
		header('Content-Length: '.((int) filesize($path)));
		readfileLowMemory($path);
		exit;
	}

	/**
	 * Fetch one business expense row.
	 *
	 * @param int $id Business expense rowid
	 * @return object Row with public aliases
	 * @throws RestException 404 or 503
	 */
	private function fetchBusinessExpenseRow(int $id): object
	{
		global $conf;
		$sql = 'SELECT t.rowid AS id, t.label, t.category, t.amount, t.date_expense AS date,';
		$sql .= ' t.fk_project AS project, t.notes, t.date_creation, t.date_modification';
		$sql .= ' FROM '.$this->db->prefix().'restplus_businessexpense AS t';
		$sql .= ' WHERE t.rowid = '.((int) $id);
		$sql .= ' AND t.entity IN (0, '.((int) $conf->entity).')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving business expense');
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj) {
			throw new RestException(404, 'Business expense with id='.((int) $id).' not found');
		}
		return $obj;
	}

	/**
	 * Enforce module rights and block external users.
	 *
	 * Business expenses belong to the company, not to a thirdparty, so an
	 * external user must never reach them through the thirdparty perimeter.
	 *
	 * @param string $permission Right name: read, create, update or delete
	 * @return void
	 * @throws RestException 403
	 */
	private function requireBusinessExpenseRight(string $permission): void
	{
		if (!DolibarrApiAccess::$user->hasRight('restplus', $permission)) {
			throw new RestException(403, 'Insufficient rights');
		}
		if ((int) DolibarrApiAccess::$user->socid > 0) {
			throw new RestException(403, 'Business expenses are not accessible to external users');
		}
	}

	/**
	 * Enqueue a business expense webhook event without failing the write.
	 *
	 * @param string $eventType Event type
	 * @param object $row       Business expense row
	 * @return void
	 */
	private function enqueueBusinessExpenseEvent(string $eventType, object $row): void
	{
		try {
			$object = new stdClass();
			$object->element = 'businessexpense';
			$object->id = isset($row->id) ? (int) $row->id : 0;
			$object->label = isset($row->label) ? (string) $row->label : '';
			$object->ref = $object->label;
			$object->category = isset($row->category) ? (string) $row->category : '';
			$object->amount = isset($row->amount) ? (int) $row->amount : 0;
			$object->date = isset($row->date) ? $row->date : null;
			$object->project = isset($row->project) ? (int) $row->project : 0;
			$object->notes = isset($row->notes) ? (string) $row->notes : null;
			$object->date_creation = isset($row->date_creation) ? $row->date_creation : null;
			$object->date_modification = isset($row->date_modification) ? $row->date_modification : null;
			$enqueue = new RestplusWebhookEnqueue($this->db);
			$enqueue->enqueueEvent($eventType, $object);
		} catch (Throwable $e) {
			// The write already succeeded; webhook queueing must never undo it.
			dol_syslog(__METHOD__.' Failed to enqueue '.$eventType.': '.$e->getMessage(), LOG_ERR);
		}
	}

	/**
	 * List business expenses with paging, filtering and sorting.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/business-expenses
	 *
	 * @throws RestException 400 Bad list parameter
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/business-expenses",
	 *     summary="List business expenses with paging, filtering and sorting",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="category", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="project", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="date_from", in="query", description="Inclusive start date", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="date_to", in="query", description="Inclusive end date", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","label","category","amount","date"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Response(response=200, description="Paged business expense list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/BusinessExpense")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for a list parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getBusinessExpenseList()
	{
		global $conf;
		$this->requireBusinessExpenseRight('read');
		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$category = $this->getSingleValueParam('category');
		$project = GETPOSTINT('project');
		$dateFromRaw = $this->getSingleValueParam('date_from');
		$dateToRaw = $this->getSingleValueParam('date_to');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::BUSINESS_EXPENSE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));

		$dateFrom = null;
		if ($dateFromRaw !== '') {
			$dateFrom = RestplusDateNormalizer::fromInput($dateFromRaw);
			if ($dateFrom === null) {
				throw new RestException(400, 'Bad value for parameter date_from');
			}
		}
		$dateTo = null;
		if ($dateToRaw !== '') {
			$dateTo = RestplusDateNormalizer::fromInput($dateToRaw);
			if ($dateTo === null) {
				throw new RestException(400, 'Bad value for parameter date_to');
			}
		}
		if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
			throw new RestException(400, 'date_from must not be after date_to');
		}

		$sql = 'SELECT t.rowid AS id, t.label, t.category, t.amount, t.date_expense AS date,';
		$sql .= ' t.fk_project AS project, t.notes, t.date_creation, t.date_modification';
		$sql .= ' FROM '.$this->db->prefix().'restplus_businessexpense AS t';
		$sql .= ' WHERE t.entity IN (0, '.((int) $conf->entity).')';
		if ($category !== '') {
			$sql .= " AND t.category = '".$this->db->escape($category)."'";
		}
		if ($project > 0) {
			$sql .= ' AND t.fk_project = '.((int) $project);
		}
		if ($dateFrom !== null) {
			$sql .= " AND t.date_expense >= '".$this->db->escape($this->db->idate($dateFrom))."'";
		}
		if ($dateTo !== null) {
			$sql .= " AND t.date_expense <= '".$this->db->escape($this->db->idate($dateTo))."'";
		}
		$sqlTotals = str_replace('SELECT t.rowid AS id', 'SELECT COUNT(t.rowid) as total', $sql);
		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving business expense list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving business expense list');
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting business expense list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving business expense list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeBusinessExpenseList($rows),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/business-expenses'),
					$this->currentListParams(array('category', 'project', 'date_from', 'date_to', 'sortfield', 'sortorder', 'pageSize'))
				),
			),
		);
	}

	/**
	 * List distinct business expense categories of the current entity.
	 *
	 * @return array{data: array<int,string>}
	 *
	 * @url GET v1/business-expenses/categories
	 *
	 * @throws RestException 403 Rights missing
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/business-expenses/categories",
	 *     summary="List business expense categories in use",
	 *     @OA\Response(response=200, description="Category names",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(type="string"))
	 *         )
	 *     ),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getBusinessExpenseCategories()
	{
		global $conf;
		$this->requireBusinessExpenseRight('read');
		$sql = 'SELECT DISTINCT t.category FROM '.$this->db->prefix().'restplus_businessexpense AS t';
		$sql .= " WHERE t.entity IN (0, ".((int) $conf->entity).") AND t.category <> ''";
		$sql .= ' ORDER BY t.category ASC';
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving business expense categories: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving business expense categories');
		}
		$categories = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$categories[] = (string) $obj->category;
		}
		$this->db->free($resql);
		return array('data' => $categories);
	}

	/**
	 * Get one business expense.
	 *
	 * @param int $id Business expense rowid
	 * @return array<string,mixed> Serialized business expense
	 *
	 * @url GET v1/business-expenses/{id}
	 *
	 * @throws RestException 403 Rights missing or external user
	 * @throws RestException 404 Business expense not found
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/business-expenses/{id}",
	 *     summary="Get one business expense",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized business expense", @OA\JsonContent(ref="#/components/schemas/BusinessExpense")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Business expense not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getBusinessExpense($id)
	{
		$this->requireBusinessExpenseRight('read');
		return $this->serializer->serializeBusinessExpense($this->fetchBusinessExpenseRow((int) $id));
	}

	/**
	 * Create a business expense.
	 *
	 * @param array $request_data Business expense fields
	 * @return array<string,mixed> Serialized business expense
	 *
	 * @url POST v1/business-expenses
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/business-expenses",
	 *     summary="Create a business expense",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/BusinessExpenseInput")),
	 *     @OA\Response(response=201, description="Serialized business expense", @OA\JsonContent(ref="#/components/schemas/BusinessExpense")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postBusinessExpense($request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		$this->requireBusinessExpenseRight('create');
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_BUSINESS_EXPENSE, $data, function () use ($data, $conf) {
			$input = RestplusResourceInput::businessExpense();
			$errors = $input->collectErrors($data);
			if (!empty($errors)) {
				throw new RestException(400, 'Validation failed', array('errors' => $errors));
			}
			if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
				throw new RestException(403, 'Creating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
			}
			$header = $input->normalizeHeader($data);
			// Validation guarantees an integer count of minor units; never round-trip through float.
			$amount = (int) $data['amount'];
			$now = dol_now();
			$sql = 'INSERT INTO '.$this->db->prefix().'restplus_businessexpense';
			$sql .= ' (entity, label, category, amount, date_expense, fk_project, notes, date_creation, date_modification)';
			$sql .= ' VALUES ('.((int) $conf->entity);
			$sql .= ", '".$this->db->escape(sanitizeVal((string) $header['label'], 'restricthtml'))."'";
			$sql .= ", '".$this->db->escape(sanitizeVal(isset($header['category']) ? (string) $header['category'] : '', 'restricthtml'))."'";
			$sql .= ', '.((int) $amount);
			$sql .= ", '".$this->db->escape($this->db->idate((int) $header['date']))."'";
			$sql .= ', '.((int) (isset($header['project']) ? $header['project'] : 0));
			$sql .= ", '".$this->db->escape(sanitizeVal(isset($header['notes']) ? (string) $header['notes'] : '', 'restricthtml'))."'";
			$sql .= ", '".$this->db->escape($this->db->idate($now))."', '".$this->db->escape($this->db->idate($now))."')";
			$this->db->begin();
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				throw new RestException(500, 'Error creating business expense: '.$this->db->lasterror());
			}
			$newId = (int) $this->db->last_insert_id($this->db->prefix().'restplus_businessexpense');
			$row = $this->fetchBusinessExpenseRow($newId);
			$this->enqueueBusinessExpenseEvent(RestplusWebhookEnqueue::EVENT_BUSINESS_EXPENSE_CREATED, $row);
			$this->db->commit();
			return $this->serializer->serializeBusinessExpense($row);
		}, 201);
	}

	/**
	 * Update a business expense.
	 *
	 * @param int $id Business expense rowid
	 * @param array $request_data Partial business expense fields
	 * @return array<string,mixed> Serialized business expense
	 *
	 * @url PUT v1/business-expenses/{id}
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Rights missing
	 * @throws RestException 404 Business expense not found
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/business-expenses/{id}",
	 *     summary="Update a business expense",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/BusinessExpenseInput")),
	 *     @OA\Response(response=200, description="Serialized business expense", @OA\JsonContent(ref="#/components/schemas/BusinessExpense")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Business expense not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putBusinessExpense($id, $request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		$this->requireBusinessExpenseRight('update');
		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::businessExpenseUpdate();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		if (isset($data['entity']) && ((int) $data['entity']) !== ((int) $conf->entity)) {
			throw new RestException(403, 'Updating with entity='.((int) $data['entity']).' MUST match the entity of your API user');
		}
		$this->fetchBusinessExpenseRow((int) $id);
		$header = $input->normalizeHeader($data);
		$sets = array();
		if (array_key_exists('label', $header)) {
			$sets[] = "label = '".$this->db->escape(sanitizeVal((string) $header['label'], 'restricthtml'))."'";
		}
		if (array_key_exists('category', $header)) {
			$sets[] = "category = '".$this->db->escape(sanitizeVal((string) $header['category'], 'restricthtml'))."'";
		}
		if (array_key_exists('amount', $data)) {
			$sets[] = 'amount = '.((int) $data['amount']);
		}
		if (array_key_exists('date', $header)) {
			$sets[] = "date_expense = '".$this->db->escape($this->db->idate((int) $header['date']))."'";
		}
		if (array_key_exists('project', $header)) {
			$sets[] = 'fk_project = '.((int) $header['project']);
		}
		if (array_key_exists('notes', $header)) {
			$sets[] = "notes = '".$this->db->escape(sanitizeVal((string) $header['notes'], 'restricthtml'))."'";
		}
		if (!empty($sets)) {
			$sets[] = "date_modification = '".$this->db->escape($this->db->idate(dol_now()))."'";
			$this->db->begin();
			$sql = 'UPDATE '.$this->db->prefix().'restplus_businessexpense SET '.implode(', ', $sets);
			$sql .= ' WHERE rowid = '.((int) $id).' AND entity IN (0, '.((int) $conf->entity).')';
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				throw new RestException(500, 'Error updating business expense: '.$this->db->lasterror());
			}
			$row = $this->fetchBusinessExpenseRow((int) $id);
			$this->enqueueBusinessExpenseEvent(RestplusWebhookEnqueue::EVENT_BUSINESS_EXPENSE_UPDATED, $row);
			$this->db->commit();
		}
		return $this->serializer->serializeBusinessExpense($this->fetchBusinessExpenseRow((int) $id));
	}

	/**
	 * Delete a business expense and its receipts.
	 *
	 * @param int $id Business expense rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/business-expenses/{id}
	 *
	 * @throws RestException 403 Rights missing
	 * @throws RestException 404 Business expense not found
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/business-expenses/{id}",
	 *     summary="Delete a business expense and its receipts",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Business expense not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteBusinessExpense($id)
	{
		global $conf;
		$this->checkRateLimit();
		$this->requireBusinessExpenseRight('delete');
		$row = $this->fetchBusinessExpenseRow((int) $id);
		$this->db->begin();
		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_businessexpense';
		$sql .= ' WHERE rowid = '.((int) $id).' AND entity IN (0, '.((int) $conf->entity).')';
		if (!$this->db->query($sql)) {
			$this->db->rollback();
			throw new RestException(500, 'Error deleting business expense: '.$this->db->lasterror());
		}
		$this->enqueueBusinessExpenseEvent(RestplusWebhookEnqueue::EVENT_BUSINESS_EXPENSE_DELETED, $row);
		$this->db->commit();
		RestplusReceiptStore::remove((int) $id, 'business-expenses');
		return array('id' => (int) $id, 'ref' => (string) $row->label, 'deleted' => true);
	}

	/**
	 * Upload a receipt on a business expense.
	 *
	 * @param int $id Business expense rowid
	 * @param array $request_data Filename and base64 content
	 * @return array<string,mixed> Stored receipt metadata
	 *
	 * @url POST v1/business-expenses/{id}/receipt
	 * @status 201
	 *
	 * @throws RestException 400 Invalid filename or base64 content
	 * @throws RestException 403 Rights missing
	 * @throws RestException 404 Business expense not found
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Storage failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/business-expenses/{id}/receipt",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     summary="Upload a receipt file on a business expense",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(type="object",
	 *         required={"filename","content_base64"},
	 *         @OA\Property(property="filename", type="string"),
	 *         @OA\Property(property="content_base64", type="string", format="byte")
	 *     )),
	 *     @OA\Response(response=201, description="Stored receipt metadata", @OA\JsonContent(type="object",
	 *         @OA\Property(property="id", type="integer"),
	 *         @OA\Property(property="filename", type="string"),
	 *         @OA\Property(property="size", type="integer")
	 *     )),
	 *     @OA\Response(response=400, description="Invalid receipt content", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Business expense not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Storage failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postBusinessExpenseReceipt($id, $request_data = null)
	{
		$this->checkRateLimit();
		$this->requireBusinessExpenseRight('update');
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost('v1/business-expenses/'.((int) $id).'/receipt', $data, function () use ($id, $data) {
			$this->fetchBusinessExpenseRow((int) $id);
			$filename = isset($data['filename']) ? (string) $data['filename'] : '';
			$content = isset($data['content_base64']) ? (string) $data['content_base64'] : '';
			if ($filename === '' || $content === '') {
				throw new RestException(400, "Fields 'filename' and 'content_base64' are mandatory");
			}
			$stored = RestplusReceiptStore::save((int) $id, $filename, $content, 'business-expenses');
			return array('id' => (int) $id, 'filename' => $stored['filename'], 'size' => $stored['size']);
		}, 201);
	}

	/**
	 * Download a business expense receipt as raw bytes.
	 *
	 * @param int $id Business expense rowid
	 * @param string $file Receipt filename
	 * @return void Streams bytes and exits
	 *
	 * @url GET v1/business-expenses/{id}/receipt/{file}
	 *
	 * @throws RestException 403 Rights missing
	 * @throws RestException 404 Business expense or receipt not found
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/business-expenses/{id}/receipt/{file}",
	 *     summary="Download a business expense receipt as raw bytes",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="file", in="path", required=true, @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Raw receipt bytes",
	 *         @OA\MediaType(mediaType="application/octet-stream", @OA\Schema(type="string", format="binary"))
	 *     ),
	 *     @OA\Response(response=403, description="Rights missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Receipt not found", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getBusinessExpenseReceipt($id, $file)
	{
		$this->requireBusinessExpenseRight('read');
		$this->fetchBusinessExpenseRow((int) $id);
		$path = RestplusReceiptStore::path((int) $id, (string) $file, 'business-expenses');
		$filename = basename($path);
		header('Content-Type: '.dol_mimetype($filename));
		header('Content-Disposition: '.RestplusDocumentDownload::buildContentDisposition($filename));
		header('Content-Length: '.((int) filesize($path)));
		readfileLowMemory($path);
		exit;
	}

	/**
	 * Fetch one tax rate row.
	 *
	 * @param int $id Tax rate rowid
	 * @return object Row with id alias
	 * @throws RestException 404 or 503
	 */
	private function fetchTaxRateRow(int $id)
	{
		global $conf;
		$sql = 'SELECT t.rowid AS id, t.entity, t.fk_pays, t.type_vat, t.code, t.taux,';
		$sql .= ' t.localtax1, t.localtax2, t.localtax1_type, t.localtax2_type, t.use_default,';
		$sql .= ' t.recuperableonly, t.note, t.active, t.accountancy_code_sell, t.accountancy_code_buy';
		$sql .= ' FROM '.$this->db->prefix().'c_tva AS t WHERE t.rowid = '.((int) $id);
		$sql .= ' AND t.entity IN (0, '.((int) $conf->entity).')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving tax rate');
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj) {
			throw new RestException(404, 'Tax rate with id='.((int) $id).' not found');
		}
		return $obj;
	}

	/**
	 * List tax rates with paging and sorting.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/tax-rates
	 *
	 * @throws RestException 400 Bad list parameter
	 * @throws RestException 503 Database error when retrieving the list
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/tax-rates",
	 *     summary="List tax rates with paging and sorting",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="country_id", in="query", @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="active", in="query", @OA\Schema(type="integer", enum={0,1})),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","code","taux"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Response(response=200, description="Paged tax rate list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/TaxRate")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad value for a list parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error when retrieving the list", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getTaxRateList()
	{
		global $conf;
		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$countryId = GETPOSTINT('country_id');
		$activeRaw = $this->getSingleValueParam('active');
		$active = (int) $activeRaw;
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::TAX_RATE_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));

		$sql = 'SELECT t.rowid AS id, t.entity, t.fk_pays, t.type_vat, t.code, t.taux,';
		$sql .= ' t.localtax1, t.localtax2, t.localtax1_type, t.localtax2_type, t.use_default,';
		$sql .= ' t.recuperableonly, t.note, t.active, t.accountancy_code_sell, t.accountancy_code_buy';
		$sql .= ' FROM '.$this->db->prefix().'c_tva AS t';
		$sql .= ' WHERE t.entity IN (0, '.((int) $conf->entity).')';
		if ($countryId > 0) {
			$sql .= ' AND t.fk_pays = '.((int) $countryId);
		}
		if ($activeRaw !== '') {
			$sql .= ' AND t.active = '.($active > 0 ? 1 : 0);
		}
		$sqlTotals = str_replace('SELECT t.rowid AS id', 'SELECT COUNT(t.rowid) as total', $sql);
		$sql .= $this->db->order($sortfield, $sortorder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error when retrieving tax rate list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving tax rate list');
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}
		$this->db->free($resql);

		$resqlTotals = $this->db->query($sqlTotals);
		if (!$resqlTotals) {
			dol_syslog(__METHOD__.' SQL error when counting tax rate list: '.$this->db->lasterror(), LOG_ERR);
			throw new RestException(503, 'Error when retrieving tax rate list');
		}
		$totalObj = $this->db->fetch_object($resqlTotals);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlTotals);

		return array(
			'data' => $this->serializer->serializeTaxRateList($rows),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$total,
					$this->listBaseUrl('v1/tax-rates'),
					$this->currentListParams(array('country_id', 'active', 'sortfield', 'sortorder', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one tax rate.
	 *
	 * @param int $id Tax rate rowid
	 * @return array<string,mixed> Serialized tax rate
	 *
	 * @url GET v1/tax-rates/{id}
	 *
	 * @throws RestException 404 Tax rate not found
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/tax-rates/{id}",
	 *     summary="Get one tax rate",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized tax rate", @OA\JsonContent(ref="#/components/schemas/TaxRate")),
	 *     @OA\Response(response=404, description="Tax rate not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getTaxRate($id)
	{
		return $this->serializer->serializeTaxRate($this->fetchTaxRateRow((int) $id));
	}

	/**
	 * Create a tax rate.
	 *
	 * @param array $request_data Tax rate fields
	 * @return array<string,mixed> Serialized tax rate
	 *
	 * @url POST v1/tax-rates
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Admin right missing
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/tax-rates",
	 *     summary="Create a tax rate",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/TaxRateInput")),
	 *     @OA\Response(response=201, description="Serialized tax rate", @OA\JsonContent(ref="#/components/schemas/TaxRate")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Admin right missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postTaxRate($request_data = null)
	{
		global $conf;
		$this->checkRateLimit();
		if (empty(DolibarrApiAccess::$user->admin)) {
			throw new RestException(403, 'Admin right required');
		}
		$data = is_array($request_data) ? $request_data : array();
		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_TAX_RATE, $data, function () use ($data, $conf) {
			$input = RestplusResourceInput::taxRate();
			$errors = $input->collectErrors($data);
			if (!empty($errors)) {
				throw new RestException(400, 'Validation failed', array('errors' => $errors));
			}
			$header = $input->normalizeHeader($data);
			$columns = array('entity', 'fk_pays', 'code', 'taux', 'localtax1', 'localtax2', 'localtax1_type', 'localtax2_type', 'type_vat', 'use_default', 'recuperableonly', 'note', 'active', 'accountancy_code_sell', 'accountancy_code_buy');
			$defaults = array(
				'entity' => (int) $conf->entity,
				'fk_pays' => 0,
				'code' => '',
				'taux' => 0,
				'localtax1' => '0',
				'localtax2' => '0',
				'localtax1_type' => '0',
				'localtax2_type' => '0',
				'type_vat' => 0,
				'use_default' => 0,
				'recuperableonly' => 0,
				'note' => '',
				'active' => 1,
				'accountancy_code_sell' => '',
				'accountancy_code_buy' => '',
			);
			$values = array();
			foreach ($columns as $column) {
				$value = array_key_exists($column, $header) ? $header[$column] : $defaults[$column];
				if (in_array($column, array('entity', 'fk_pays', 'type_vat', 'use_default', 'recuperableonly', 'active'), true)) {
					$values[] = (string) ((int) $value);
				} elseif ($column === 'taux') {
					$values[] = (string) ((float) $value);
				} else {
					$values[] = "'".$this->db->escape((string) $value)."'";
				}
			}
			$sql = 'INSERT INTO '.$this->db->prefix().'c_tva ('.implode(', ', $columns).') VALUES ('.implode(', ', $values).')';
			if (!$this->db->query($sql)) {
				throw new RestException(500, 'Error creating tax rate: '.$this->db->lasterror());
			}
			$newId = (int) $this->db->last_insert_id($this->db->prefix().'c_tva');
			return $this->serializer->serializeTaxRate($this->fetchTaxRateRow($newId));
		}, 201);
	}

	/**
	 * Update a tax rate.
	 *
	 * @param int $id Tax rate rowid
	 * @param array $request_data Partial tax rate fields
	 * @return array<string,mixed> Serialized tax rate
	 *
	 * @url PUT v1/tax-rates/{id}
	 *
	 * @throws RestException 400 Validation failed
	 * @throws RestException 403 Admin right missing
	 * @throws RestException 404 Tax rate not found
	 * @throws RestException 500 Update failed
	 *
	 * @OA\Put(
	 *     path="/restplus/v1/tax-rates/{id}",
	 *     summary="Update a tax rate",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/TaxRateInput")),
	 *     @OA\Response(response=200, description="Serialized tax rate", @OA\JsonContent(ref="#/components/schemas/TaxRate")),
	 *     @OA\Response(response=400, description="Validation failed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Admin right missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Tax rate not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Update failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function putTaxRate($id, $request_data = null)
	{
		$this->checkRateLimit();
		if (empty(DolibarrApiAccess::$user->admin)) {
			throw new RestException(403, 'Admin right required');
		}
		$data = is_array($request_data) ? $request_data : array();
		$input = RestplusResourceInput::taxRate();
		$errors = $input->collectUpdateErrors($data);
		if (!empty($errors)) {
			throw new RestException(400, 'Validation failed', array('errors' => $errors));
		}
		$this->fetchTaxRateRow((int) $id);
		$header = $input->normalizeHeader($data);
		$sets = array();
		$intFields = array('fk_pays', 'type_vat', 'use_default', 'recuperableonly', 'active');
		$stringFields = array('code', 'localtax1', 'localtax2', 'localtax1_type', 'localtax2_type', 'note', 'accountancy_code_sell', 'accountancy_code_buy');
		foreach ($intFields as $field) {
			if (array_key_exists($field, $header)) {
				$sets[] = $field.' = '.((int) $header[$field]);
			}
		}
		if (array_key_exists('taux', $header)) {
			$sets[] = 'taux = '.((float) $header['taux']);
		}
		foreach ($stringFields as $field) {
			if (array_key_exists($field, $header)) {
				$sets[] = $field." = '".$this->db->escape((string) $header[$field])."'";
			}
		}
		if (!empty($sets)) {
			$sql = 'UPDATE '.$this->db->prefix().'c_tva SET '.implode(', ', $sets).' WHERE rowid = '.((int) $id);
			if (!$this->db->query($sql)) {
				throw new RestException(500, 'Error updating tax rate: '.$this->db->lasterror());
			}
		}
		return $this->serializer->serializeTaxRate($this->fetchTaxRateRow((int) $id));
	}

	/**
	 * Delete a tax rate when no document or product uses it.
	 *
	 * @param int $id Tax rate rowid
	 * @return array<string,mixed> Identity of the deleted resource
	 *
	 * @url DELETE v1/tax-rates/{id}
	 *
	 * @throws RestException 403 Admin right missing
	 * @throws RestException 404 Tax rate not found
	 * @throws RestException 409 Tax rate is in use
	 * @throws RestException 500 Deletion failed
	 *
	 * @OA\Delete(
	 *     path="/restplus/v1/tax-rates/{id}",
	 *     summary="Delete a tax rate when no document or product uses it",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Identity of the deleted resource", @OA\JsonContent(ref="#/components/schemas/DeleteResult")),
	 *     @OA\Response(response=403, description="Admin right missing", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Tax rate not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Tax rate is in use", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Deletion failed", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function deleteTaxRate($id)
	{
		$this->checkRateLimit();
		if (empty(DolibarrApiAccess::$user->admin)) {
			throw new RestException(403, 'Admin right required');
		}
		$row = $this->fetchTaxRateRow((int) $id);
		$rate = (float) $row->taux;
		$code = (string) $row->code;
		$tables = array(
			array('facturedet', 'vat_src_code'),
			array('propaldet', 'vat_src_code'),
			array('commandedet', 'vat_src_code'),
			array('product', 'default_vat_code'),
		);
		foreach ($tables as $table) {
			$sql = 'SELECT COUNT(rowid) AS total FROM '.$this->db->prefix().$table[0];
			$sql .= ' WHERE tva_tx = '.((float) $rate);
			if ($code !== '') {
				$sql .= " OR ".$table[1]." = '".$this->db->escape($code)."'";
			}
			$resql = $this->db->query($sql);
			if ($resql) {
				$obj = $this->db->fetch_object($resql);
				$this->db->free($resql);
				if ($obj && (int) $obj->total > 0) {
					throw new RestException(409, 'Tax rate is in use and cannot be deleted');
				}
			}
		}
		$sql = 'DELETE FROM '.$this->db->prefix().'c_tva WHERE rowid = '.((int) $id);
		if (!$this->db->query($sql)) {
			throw new RestException(500, 'Error deleting tax rate: '.$this->db->lasterror());
		}
		return array('id' => (int) $id, 'ref' => $code, 'deleted' => true);
	}

	/**
	 * Enforce read access to the accounting ledger.
	 *
	 * The rule lives in RestplusAccounting so the unit suite covers the
	 * external-user and missing-right refusals without booting Dolibarr.
	 *
	 * @return void
	 * @throws RestException 403 When the caller cannot read the ledger
	 */
	private function requireAccountingReadRight(): void
	{
		RestplusAccounting::requireReadRight(DolibarrApiAccess::$user);
	}

	/**
	 * Read a single-value query parameter, rejecting array input.
	 *
	 * GETPOST returns an array for ?name[]=x; with strict_types that would
	 * reach string-typed calls as a TypeError (500) instead of a 400.
	 *
	 * @param string $name   Parameter name
	 * @param string $filter GETPOST filter, nohtml by default
	 * @return string Raw string value, empty string when absent
	 * @throws RestException 400 When the parameter is an array
	 */
	private function getSingleValueParam(string $name, string $filter = 'nohtml'): string
	{
		// Check the RAW input before GETPOST: most sanitizers (nohtml, int...)
		// cast an array to the string "Array", so is_array() on the GETPOST
		// result would never fire. Only aZ09comma/alpha pass arrays through.
		// The raw value is used solely to reject arrays, never as a value:
		// the parameter still flows through GETPOST sanitization below.
		$raw = $_GET[$name] ?? $_POST[$name] ?? null;
		if (is_array($raw)) {
			throw new RestException(400, 'Bad value for parameter '.$name.'. Expected a single value');
		}
		return RestplusListQuery::singleValueString(GETPOST($name, $filter), $name);
	}

	/**
	 * List accounting journal entries with filters and paging.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/accounting/journal-entries
	 *
	 * @throws RestException 400 Bad filter or paging parameter
	 * @throws RestException 403 Missing accounting read right
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/accounting/journal-entries",
	 *     summary="List accounting journal entries",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="date_from", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="date_to", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="account", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="piece", in="query", description="Prefix match on doc_ref or ref, exact on numeric piece_num", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="thirdparty", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","date","piece_num","doc_ref","account","debit","credit"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Response(response=200, description="Paged journal entry list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/JournalEntry")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad filter or paging parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Missing accounting read right", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getAccountingJournalEntryList()
	{
		global $conf;
		$this->requireAccountingReadRight();
		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::JOURNAL_ENTRY_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$filters = array(
			'date_from' => $this->getSingleValueParam('date_from'),
			'date_to' => $this->getSingleValueParam('date_to'),
			'account' => $this->getSingleValueParam('account'),
			'piece' => $this->getSingleValueParam('piece'),
			'thirdparty' => $this->getSingleValueParam('thirdparty'),
		);
		$accounting = new RestplusAccounting($this->db);
		$result = $accounting->fetchJournalEntries((int) $conf->entity, $filters, $page, $pageSize, $sortfield, $sortorder);

		return array(
			'data' => $this->serializer->serializeJournalEntryList($result['rows']),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$result['total'],
					$this->listBaseUrl('v1/accounting/journal-entries'),
					$this->currentListParams(array('date_from', 'date_to', 'account', 'piece', 'thirdparty', 'sortfield', 'sortorder', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one accounting journal entry.
	 *
	 * @param int $id Journal entry rowid
	 * @return array<string,mixed> Serialized journal entry
	 *
	 * @url GET v1/accounting/journal-entries/{id}
	 *
	 * @throws RestException 403 Missing accounting read right
	 * @throws RestException 404 Journal entry not found
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/accounting/journal-entries/{id}",
	 *     summary="Get one accounting journal entry",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized journal entry", @OA\JsonContent(ref="#/components/schemas/JournalEntry")),
	 *     @OA\Response(response=403, description="Missing accounting read right", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Journal entry not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getAccountingJournalEntry($id)
	{
		global $conf;
		$this->requireAccountingReadRight();
		$accounting = new RestplusAccounting($this->db);
		return $this->serializer->serializeJournalEntry($accounting->fetchJournalEntry((int) $id, (int) $conf->entity));
	}

	/**
	 * Create a manual journal entry (balanced piece) in one call.
	 *
	 * The whole piece commits in one transaction: a failure on any line
	 * rolls every line back, so the API can never leave an unbalanced
	 * journal behind. The pure invariants (balanced piece, one-sided
	 * lines) are checked before the transaction opens; the database-backed
	 * rules (open fiscal period, known active accounts and journal, fresh
	 * piece number) mirror the core bookkeeping card. The core
	 * BOOKKEEPING_CREATE trigger fires per line, so other modules react
	 * like on a UI-created entry. Honors the Idempotency-Key header like
	 * the other write endpoints. External users are refused.
	 *
	 * @param array $request_data Piece header plus a lines array, amounts in integer minor units
	 * @return array<string,mixed> Created piece: header plus the serialized lines
	 *
	 * @url POST v1/accounting/journal-entries
	 * @status 201
	 *
	 * @throws RestException 400 Validation failed, unbalanced piece, closed or missing fiscal period, unknown account or journal, reused piece_num
	 * @throws RestException 401 Authentication required
	 * @throws RestException 403 Rights missing or external user
	 * @throws RestException 409 Idempotency key already being processed
	 * @throws RestException 422 Idempotency key reused with a different payload
	 * @throws RestException 500 Creation failed (rolled back)
	 * @throws RestException 503 Database error
	 *
	 * @OA\Post(
	 *     path="/restplus/v1/accounting/journal-entries",
	 *     summary="Create a manual journal entry (balanced piece)",
	 *     description="Atomic balanced piece in one transaction. Amounts are integer minor units; the piece must balance (total debit = total credit) and each line is one-sided. doc_date must fall on an open fiscal period, accounts and journal must be active in the entity. Fires the core BOOKKEEPING_CREATE trigger per line. External users are refused.",
	 *     @OA\Parameter(name="Idempotency-Key", in="header", description="Makes the create safe to retry. Same key + same payload replays the stored response, same key + different payload answers 422, concurrent same key answers 409.", @OA\Schema(type="string")),
	 *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/JournalEntryInput")),
	 *     @OA\Response(response=201, description="Created piece with its serialized lines", @OA\JsonContent(ref="#/components/schemas/JournalEntryPiece")),
	 *     @OA\Response(response=400, description="Validation failed, unbalanced piece, closed or missing fiscal period, unknown account or journal, reused piece_num", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=401, description="Authentication required", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Rights missing or external user", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=409, description="Idempotency key already being processed", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=422, description="Idempotency key reused with a different payload", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=500, description="Creation failed (rolled back)", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function postAccountingJournalEntry($request_data = null)
	{
		$this->checkRateLimit();
		RestplusAccounting::requireWriteRight(DolibarrApiAccess::$user);

		$data = is_array($request_data) ? $request_data : array();

		return $this->idempotentPost(self::IDEMPOTENCY_ENDPOINT_JOURNAL_ENTRY, $data, function () use ($data) {
			return $this->createJournalEntryPiece($data);
		}, 201);
	}

	/**
	 * Validate and persist the piece behind postAccountingJournalEntry.
	 *
	 * @param array<string,mixed> $data Boundary payload, already checked as an array
	 * @return array<string,mixed> Created piece with serialized lines
	 * @throws RestException When validation or creation fails
	 */
	private function createJournalEntryPiece(array $data): array
	{
		global $conf;

		$payload = RestplusJournalEntry::parse($data);
		$accounting = new RestplusAccounting($this->db);
		$result = $accounting->createJournalEntry(
			$payload,
			(int) $conf->entity,
			DolibarrApiAccess::$user,
			getDolGlobalString('ACCOUNTANCY_FISCAL_PERIOD_MODE')
		);

		return array(
			'piece_num' => $result['piece_num'],
			'ref' => $result['ref'],
			'doc_date' => $payload['doc_date'],
			'doc_ref' => $payload['doc_ref'],
			'doc_type' => $payload['doc_type'],
			'code_journal' => $payload['code_journal'],
			'journal_label' => $result['journal_label'],
			'lines' => $this->serializer->serializeJournalEntryList($result['rows']),
		);
	}

	/**
	 * List chart of accounts rows with filters and paging.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>}}
	 *
	 * @url GET v1/accounting/accounts
	 *
	 * @throws RestException 400 Bad paging or sort parameter
	 * @throws RestException 403 Missing accounting read right
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/accounting/accounts",
	 *     summary="List chart of accounts rows",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="account_number", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="label", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="pcg_type", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="active", in="query", @OA\Schema(type="integer", enum={0,1})),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"rowid","account_number","label","pcg_type"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Response(response=200, description="Paged account list",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/AccountingAccount")),
	 *             @OA\Property(property="meta", type="object", @OA\Property(property="paging", ref="#/components/schemas/Paging"))
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad paging or sort parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Missing accounting read right", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getAccountingAccountList()
	{
		global $conf;
		$this->requireAccountingReadRight();
		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::ACCOUNTING_ACCOUNT_SORTFIELDS, 'rowid');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$filters = array(
			'account_number' => $this->getSingleValueParam('account_number'),
			'label' => $this->getSingleValueParam('label'),
			'pcg_type' => $this->getSingleValueParam('pcg_type'),
			'active' => $this->getSingleValueParam('active'),
		);
		$accounting = new RestplusAccounting($this->db);
		$result = $accounting->fetchAccounts((int) $conf->entity, $filters, $page, $pageSize, $sortfield, $sortorder);

		return array(
			'data' => $this->serializer->serializeAccountList($result['rows']),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$result['total'],
					$this->listBaseUrl('v1/accounting/accounts'),
					$this->currentListParams(array('account_number', 'label', 'pcg_type', 'active', 'sortfield', 'sortorder', 'pageSize'))
				),
			),
		);
	}

	/**
	 * Get one chart of accounts row.
	 *
	 * @param int $id Account rowid
	 * @return array<string,mixed> Serialized account
	 *
	 * @url GET v1/accounting/accounts/{id}
	 *
	 * @throws RestException 403 Missing accounting read right
	 * @throws RestException 404 Account not found
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/accounting/accounts/{id}",
	 *     summary="Get one chart of accounts row",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Response(response=200, description="Serialized account", @OA\JsonContent(ref="#/components/schemas/AccountingAccount")),
	 *     @OA\Response(response=403, description="Missing accounting read right", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Account not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getAccountingAccount($id)
	{
		global $conf;
		$this->requireAccountingReadRight();
		$accounting = new RestplusAccounting($this->db);
		return $this->serializer->serializeAccount($accounting->fetchAccount((int) $id, (int) $conf->entity));
	}

	/**
	 * Compute one account balance over an optional date range.
	 *
	 * @param int $id Account rowid
	 * @return array<string,mixed> Serialized account balance
	 *
	 * @url GET v1/accounting/accounts/{id}/balance
	 *
	 * @throws RestException 400 Bad date filter
	 * @throws RestException 403 Missing accounting read right
	 * @throws RestException 404 Account not found
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/accounting/accounts/{id}/balance",
	 *     summary="Compute one account balance",
	 *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
	 *     @OA\Parameter(name="date_from", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="date_to", in="query", @OA\Schema(type="string")),
	 *     @OA\Response(response=200, description="Serialized account balance", @OA\JsonContent(ref="#/components/schemas/AccountBalance")),
	 *     @OA\Response(response=400, description="Bad date filter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Missing accounting read right", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=404, description="Account not found", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getAccountingAccountBalance($id)
	{
		global $conf;
		$this->requireAccountingReadRight();
		$dateFrom = RestplusAccounting::normalizeDateFilter($this->getSingleValueParam('date_from'), 'date_from');
		$dateTo = RestplusAccounting::normalizeDateFilter($this->getSingleValueParam('date_to'), 'date_to');
		$accounting = new RestplusAccounting($this->db);
		return $this->serializer->serializeAccountBalance(
			$accounting->fetchAccountBalance((int) $id, (int) $conf->entity, $dateFrom, $dateTo)
		);
	}

	/**
	 * Compute trial balance totals per account over a period.
	 *
	 * @return array{data: array<int,array<string,mixed>>, meta: array{paging: array<string,mixed>, totals: array{debit: int, credit: int, balance: int}}}
	 *
	 * @url GET v1/accounting/trial-balance
	 *
	 * @throws RestException 400 Bad date, paging or sort parameter
	 * @throws RestException 403 Missing accounting read right
	 * @throws RestException 503 Database error
	 *
	 * @OA\Get(
	 *     path="/restplus/v1/accounting/trial-balance",
	 *     summary="Compute trial balance totals per account",
	 *     description="Totals cover the whole period; rows are paged. One ledger scan feeds rows, count and totals.",
	 *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", minimum=0)),
	 *     @OA\Parameter(name="pageSize", in="query", @OA\Schema(type="integer", minimum=1, maximum=1000)),
	 *     @OA\Parameter(name="date_from", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="date_to", in="query", @OA\Schema(type="string")),
	 *     @OA\Parameter(name="sortfield", in="query", @OA\Schema(type="string", enum={"account_number","label","debit","credit"})),
	 *     @OA\Parameter(name="sortorder", in="query", @OA\Schema(type="string", enum={"ASC","DESC"})),
	 *     @OA\Response(response=200, description="Paged trial balance",
	 *         @OA\JsonContent(type="object",
	 *             @OA\Property(property="data", type="array", @OA\Items(ref="#/components/schemas/TrialBalanceRow")),
	 *             @OA\Property(property="meta", type="object",
	 *                 @OA\Property(property="paging", ref="#/components/schemas/Paging"),
	 *                 @OA\Property(property="totals", ref="#/components/schemas/TrialBalanceTotals")
	 *             )
	 *         )
	 *     ),
	 *     @OA\Response(response=400, description="Bad date, paging or sort parameter", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=403, description="Missing accounting read right", @OA\JsonContent(ref="#/components/schemas/Error")),
	 *     @OA\Response(response=503, description="Database error", @OA\JsonContent(ref="#/components/schemas/Error"))
	 * )
	 */
	public function getAccountingTrialBalance()
	{
		global $conf;
		$this->requireAccountingReadRight();
		$page = RestplusListQuery::normalizePage(GETPOSTINT('page'));
		$pageSize = RestplusListQuery::normalizePageSize(GETPOSTINT('pageSize'));
		$dateFrom = RestplusAccounting::normalizeDateFilter($this->getSingleValueParam('date_from'), 'date_from');
		$dateTo = RestplusAccounting::normalizeDateFilter($this->getSingleValueParam('date_to'), 'date_to');
		$sortfield = RestplusListQuery::normalizeSortfield($this->getSingleValueParam('sortfield'), self::TRIAL_BALANCE_SORTFIELDS, 'account_number');
		$sortorder = RestplusListQuery::normalizeSortorder($this->getSingleValueParam('sortorder'));
		$accounting = new RestplusAccounting($this->db);
		$result = $accounting->fetchTrialBalance((int) $conf->entity, $dateFrom, $dateTo, $page, $pageSize, $sortfield, $sortorder);

		return array(
			'data' => $this->serializer->serializeTrialBalanceList($result['rows']),
			'meta' => array(
				'paging' => RestplusListQuery::buildPaging(
					$page,
					$pageSize,
					$result['total'],
					$this->listBaseUrl('v1/accounting/trial-balance'),
					$this->currentListParams(array('date_from', 'date_to', 'sortfield', 'sortorder', 'pageSize'))
				),
				'totals' => $result['totals'],
			),
		);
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
