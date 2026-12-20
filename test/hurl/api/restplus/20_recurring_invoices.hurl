# test/hurl/api/restplus/20_recurring_invoices.hurl
# Tests for the Restplus recurring invoice endpoints.
# Preconditions: the restplus module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey and socid variables. A thirdparty
#   with id {{socid}} must exist and be readable by the API key user.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. The pins below are verified live on
#   Dolibarr 20.0.4 and 24.0.4 through the docker harness of test/docker/.
#   The 201 create pin is the regression test of issue #16: on Dolibarr
#   20.0 the insert must skip the columns the 20.0 schema does not have
#   (rule_for_lines_dates, fk_societe_rib).

# Unknown header field is rejected with a collected error list.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
  "unknown_field_xyz": "should be rejected"
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "unknown_field_xyz"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Missing required title is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}}
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "title"
body not contains "xdebug-error"

# Missing required socid is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "title": "Monthly retainer"
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "socid"
body not contains "xdebug-error"

# Frequency without unit is rejected, like core setFrequencyAndUnit.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
  "frequency": 1
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "unit_frequency"
body not contains "xdebug-error"

# Unknown line field is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
  "lines": [
    { "desc": "Line 1", "subprice": 100, "qty": 1, "tva_tx": 20, "bad_field": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "bad_field"
body not contains "xdebug-error"

# Money as float is rejected: minor units must be integers.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
  "lines": [
    { "desc": "Line 1", "subprice": 19.99, "qty": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "subprice"
body not contains "xdebug-error"

# Nonexistent thirdparty returns 404.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": 999999999,
  "title": "Monthly retainer"
}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Unknown recurring invoice id returns 404 on GET, PUT and DELETE.
GET http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"

PUT http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices/999999999
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "title": "Nope"
}
HTTP 404
[Asserts]
body not contains "xdebug-error"

DELETE http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"

# Bad status filter on the list returns 400.
GET http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices?status=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"
body not contains "xdebug-error"

# Happy path: create with one line returns the full serialized resource.
# Regression pin for issue #16: this create failed with a 500 on Dolibarr
# 20.0 before the insert learned to skip the missing columns.
POST http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "CI monthly retainer",
  "frequency": 1,
  "unit_frequency": "m",
  "date_when": "2027-01-01 00:00:00",
  "lines": [
    { "desc": "Line 1", "subprice": 10000, "qty": 2, "tva_tx": 20 }
  ]
}
HTTP 201
[Captures]
rec_id: jsonpath "$.id"
[Asserts]
jsonpath "$.socid" == {{socid}}
jsonpath "$.title" == "CI monthly retainer"
jsonpath "$.frequency" == 1
jsonpath "$.unit_frequency" == "m"
jsonpath "$.total_ht" == 20000
jsonpath "$.total_tva" == 4000
jsonpath "$.total_ttc" == 24000
jsonpath "$.lines" count == 1
jsonpath "$.lines[0].desc" == "Line 1"
jsonpath "$.lines[0].subprice" == 10000
jsonpath "$.date_when" matches "^\\d{4}-\\d{2}-\\d{2}T"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# The created template reads back with its line.
GET http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices/{{rec_id}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{rec_id}}
jsonpath "$.title" == "CI monthly retainer"
jsonpath "$.lines" count == 1
body not contains "xdebug-error"

# Update writes only the provided fields and echoes the full resource.
PUT http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices/{{rec_id}}
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "title": "CI monthly retainer updated"
}
HTTP 200
[Asserts]
jsonpath "$.id" == {{rec_id}}
jsonpath "$.title" == "CI monthly retainer updated"
body not contains "xdebug-error"

# Delete removes the template, and a later read returns 404.
DELETE http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices/{{rec_id}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.deleted" == true

GET http://{{hostnport}}/api/index.php/restplus/v1/recurring-invoices/{{rec_id}}
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"
