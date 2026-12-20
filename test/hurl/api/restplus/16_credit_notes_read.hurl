# test/hurl/api/restplus/16_credit_notes_read.hurl
# GET tests for the Restplus credit note list ref_ext filter.
# Preconditions: the restplus module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey, invoiceid and creditnoteid
#   variables. The harness setup script creates the credit note fixture
#   (ref_ext RESTPLUS-CI-CN-001, source invoice {{invoiceid}}, draft).
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]

# The ref_ext filter matches exactly on the credit note list.
GET http://{{hostnport}}/api/index.php/restplus/v1/credit-notes?ref_ext=RESTPLUS-CI-CN-001
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1
jsonpath "$.data[0].ref_ext" == "RESTPLUS-CI-CN-001"
body not contains "xdebug-error"

# A zero match answers 200 with an empty data array, not an error.
GET http://{{hostnport}}/api/index.php/restplus/v1/credit-notes?ref_ext=NO-SUCH-REF
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count == 0

# The ref_ext filter combines with source_invoice_id using AND. The
# fixture credit note points at the fixture invoice.
GET http://{{hostnport}}/api/index.php/restplus/v1/credit-notes?ref_ext=RESTPLUS-CI-CN-001&source_invoice_id={{invoiceid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1

# A contradicting source_invoice_id returns zero rows, not an error.
GET http://{{hostnport}}/api/index.php/restplus/v1/credit-notes?ref_ext=RESTPLUS-CI-CN-001&source_invoice_id=999999999
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count == 0

# The ref_ext filter combines with status using AND. The fixture credit
# note is a draft.
GET http://{{hostnport}}/api/index.php/restplus/v1/credit-notes?ref_ext=RESTPLUS-CI-CN-001&status=draft
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1

# Array input is rejected with 400 on the raw input, like every single
# value parameter.
GET http://{{hostnport}}/api/index.php/restplus/v1/credit-notes?ref_ext%5B%5D=x
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "ref_ext"
body not contains "xdebug-error"
body not contains "TypeError"
