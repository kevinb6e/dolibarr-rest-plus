# test/hurl/api/dolibridge/05_invoices_create.hurl
# POST tests for the Dolibridge invoice create-with-lines endpoint.
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport and dolapikey variables. A thirdparty with
#   id {{socid}} must exist and be readable by the API key user.
# Run with:
#   hurl --variable hostnport=127.0.0.1:8080 --variable dolapikey=<key> \
#     --variable socid=1 --test test/hurl/api/dolibridge/05_invoices_create.hurl
#
# STATUS: NOT RUN. No live Dolibarr instance was available when this file
#   was written. The 400 pins follow directly from the endpoint code.
#   201/403/404 pins are deliberately absent until someone confirms them
#   against a live instance.

# Unknown header field is rejected with a collected error list.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "unknown_field_xyz": "should be rejected"
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "unknown_field_xyz"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Missing required socid is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "type": 0
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "socid"
body not contains "xdebug-error"

# Unknown line field is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "lines": [
    { "desc": "Line 1", "subprice": 100, "qty": 1, "tva_tx": 20, "bad_field": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "bad_field"
body not contains "xdebug-error"

# Nonexistent thirdparty returns 404.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": 999999999,
  "type": 0
}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# TODO after first live run: pin 201 with full serialized resource including
#   lines array, integer minor units for money fields, and Location header.
#   Pin 403 for API key without facture->creer right.
