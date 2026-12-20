# test/hurl/api/restplus/16_payments.hurl
# Payment allocation tests for issue #49: every payment shape must carry
#   the per-invoice shares (allocations) read from llx_paiement_facture.
# Preconditions: the restplus module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey, dolapikey_restricted, socid,
#   payablea, payableb, splitpaymentid, paymentmodeid and runid variables.
#   The harness setup script creates the fixtures: two validated invoices
#   (A total 100.00, B total 60.00) and a split payment of 60.00 shared
#   40.00 on A and 20.00 on B.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 and 24.0.4 through
#   the docker harness of test/docker/. Every pin below was confirmed
#   against a real instance.

# Register a payment on invoice A through the invoice action. Invoice A
# totals 100.00 and the split payment already took 40.00, so 25.00 fits
# the remaining 60.00. The response must carry the allocation.
POST http://{{hostnport}}/api/index.php/restplus/v1/invoices/{{payablea}}/register-payment
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
Idempotency-Key: pay-single-{{runid}}
{"amount": 2500, "payment_mode_id": {{paymentmodeid}}, "close_paid_invoices": 0}
HTTP 201
[Captures]
single_payment_id: jsonpath "$.id"
[Asserts]
jsonpath "$.amount" == 2500
jsonpath "$.allocations" count == 1
jsonpath "$.allocations[0].invoice_id" == {{payablea}}
jsonpath "$.allocations[0].amount" == 2500
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# The single read carries the same allocation.
GET http://{{hostnport}}/api/index.php/restplus/v1/payments/{{single_payment_id}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.amount" == 2500
jsonpath "$.allocations" count == 1
jsonpath "$.allocations[0].invoice_id" == {{payablea}}
jsonpath "$.allocations[0].amount" == 2500

# The split payment read shows both invoice shares and keeps its total.
# The allocation order follows the insertion order (invoice A first).
GET http://{{hostnport}}/api/index.php/restplus/v1/payments/{{splitpaymentid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.amount" == 6000
jsonpath "$.allocations" count == 2
jsonpath "$.allocations[0].invoice_id" == {{payablea}}
jsonpath "$.allocations[0].amount" == 4000
jsonpath "$.allocations[1].invoice_id" == {{payableb}}
jsonpath "$.allocations[1].amount" == 2000

# The list carries the allocations too. Filters pick the fixture payments
# out of the list whatever their position.
GET http://{{hostnport}}/api/index.php/restplus/v1/payments?pageSize=100
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 2
jsonpath "$.data[?(@.id == {{splitpaymentid}})].amount" contains 6000
jsonpath "$.data[?(@.id == {{splitpaymentid}})].allocations[0].amount" contains 4000
jsonpath "$.data[?(@.id == {{splitpaymentid}})].allocations[1].amount" contains 2000
jsonpath "$.data[?(@.id == {{single_payment_id}})].allocations[0].amount" contains 2500
jsonpath "$.data[?(@.id == {{single_payment_id}})].allocations[0].invoice_id" contains {{payablea}}

# The invoice embed makes the share of each payment unambiguous. Invoice A
# holds the split payment and the single payment created above.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices/{{payablea}}?include=payments
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.payments" count == 2
jsonpath "$.payments[?(@.id == {{splitpaymentid}})].allocations[0].invoice_id" contains {{payablea}}
jsonpath "$.payments[?(@.id == {{splitpaymentid}})].allocations[0].amount" contains 4000
jsonpath "$.payments[?(@.id == {{single_payment_id}})].allocations[0].amount" contains 2500

# Invoice B holds only the split payment. Its allocations list both shares,
# and the entry matching invoice B carries the 20.00 share.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices/{{payableb}}?include=payments
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.payments" count == 1
jsonpath "$.payments[0].id" == {{splitpaymentid}}
jsonpath "$.payments[0].amount" == 6000
jsonpath "$.payments[0].allocations" count == 2
jsonpath "$.payments[0].allocations[1].invoice_id" == {{payableb}}
jsonpath "$.payments[0].allocations[1].amount" == 2000

# Create a payment directly on invoice B. Invoice B totals 60.00 and the
# split payment already took 20.00, so 10.00 fits the remaining 40.00.
# This is the LAST payment the suite creates: the run.sh verify step reads
# its payment.created webhook event and expects the allocation below.
POST http://{{hostnport}}/api/index.php/restplus/v1/payments
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
Idempotency-Key: pay-direct-{{runid}}
{"invoice_id": {{payableb}}, "amount": 1000, "payment_mode_id": {{paymentmodeid}}, "close_paid_invoices": 0}
HTTP 201
[Asserts]
jsonpath "$.amount" == 1000
jsonpath "$.allocations" count == 1
jsonpath "$.allocations[0].invoice_id" == {{payableb}}
jsonpath "$.allocations[0].amount" == 1000

# An unknown payment id answers 404.
GET http://{{hostnport}}/api/index.php/restplus/v1/payments/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"

# An API key without the facture read right is rejected with 403.
GET http://{{hostnport}}/api/index.php/restplus/v1/payments
DOLAPIKEY: {{dolapikey_restricted}}
HTTP 403
[Asserts]
body contains "rights"

# The register-payment action refuses a caller without the create right.
POST http://{{hostnport}}/api/index.php/restplus/v1/invoices/{{payablea}}/register-payment
DOLAPIKEY: {{dolapikey_restricted}}
Content-Type: application/json
{"amount": 100, "payment_mode_id": {{paymentmodeid}}}
HTTP 403
[Asserts]
body contains "rights"
