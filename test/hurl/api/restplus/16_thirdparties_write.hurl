# test/hurl/api/restplus/16_thirdparties_write.hurl
# Write round-trip pins for the Restplus thirdparty endpoints (issue #44).
# A consumer that mirrors a billing identity must read back every field it
# wrote. Preconditions: the restplus module is deployed and enabled, and
#   the runner supplies hostnport, dolapikey and runid variables. The runid
#   variable keeps emails, ref_ext and code_client unique across reruns on
#   a kept instance. The created thirdparty is deleted at the end so the
#   suite leaves no fixture behind. The creation timestamp travels as
#   date_creation: core sets no datec property on Societe, so datec is
#   not pinned here.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 and 24.0.4 through
#   the docker harness of test/docker/. Every pin below was confirmed
#   against a real instance.

# Create with the mirrorable billing fields, the core alias name and
# country_code. The 201 echoes the complete stored record.
POST http://{{hostnport}}/api/index.php/restplus/v1/thirdparties
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "name": "Restplus CI Mirror Customer",
  "email": "mirror-{{runid}}@example.com",
  "phone": "+33100000009",
  "address": "9 rue du Test",
  "zip": "69001",
  "town": "Lyon",
  "country_code": "FR",
  "tva_intra": "FR12345678901",
  "ref_ext": "mirror-{{runid}}",
  "client": 1,
  "code_client": "C-MIRROR-{{runid}}"
}
HTTP 201
[Captures]
mirror_id: jsonpath "$.id"
[Asserts]
jsonpath "$.nom" == "Restplus CI Mirror Customer"
jsonpath "$.name" == "Restplus CI Mirror Customer"
jsonpath "$.email" == "mirror-{{runid}}@example.com"
jsonpath "$.phone" == "+33100000009"
jsonpath "$.address" == "9 rue du Test"
jsonpath "$.zip" == "69001"
jsonpath "$.town" == "Lyon"
jsonpath "$.country_code" == "FR"
jsonpath "$.country_id" > 0
jsonpath "$.tva_intra" == "FR12345678901"
jsonpath "$.ref_ext" == "mirror-{{runid}}"
jsonpath "$.client" == 1
jsonpath "$.code_client" == "C-MIRROR-{{runid}}"
jsonpath "$.date_creation" exists
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# The single read gives back the same mirrorable fields.
GET http://{{hostnport}}/api/index.php/restplus/v1/thirdparties/{{mirror_id}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{mirror_id}}
jsonpath "$.name" == "Restplus CI Mirror Customer"
jsonpath "$.address" == "9 rue du Test"
jsonpath "$.country_code" == "FR"
jsonpath "$.tva_intra" == "FR12345678901"
jsonpath "$.ref_ext" == "mirror-{{runid}}"
jsonpath "$.code_client" == "C-MIRROR-{{runid}}"
jsonpath "$.date_creation" exists
body not contains "xdebug-error"

# The update echoes the complete record, untouched fields included.
PUT http://{{hostnport}}/api/index.php/restplus/v1/thirdparties/{{mirror_id}}
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "town": "Paris",
  "zip": "75001"
}
HTTP 200
[Asserts]
jsonpath "$.town" == "Paris"
jsonpath "$.zip" == "75001"
jsonpath "$.address" == "9 rue du Test"
jsonpath "$.tva_intra" == "FR12345678901"
jsonpath "$.ref_ext" == "mirror-{{runid}}"
jsonpath "$.code_client" == "C-MIRROR-{{runid}}"
jsonpath "$.date_creation" exists
body not contains "xdebug-error"

# Sending both twins of one value is rejected, not silently resolved.
POST http://{{hostnport}}/api/index.php/restplus/v1/thirdparties
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "nom": "Twin A {{runid}}",
  "name": "Twin B {{runid}}"
}
HTTP 400
[Asserts]
body contains "aliases"
body not contains "xdebug-error"

# An unknown country_code is rejected instead of stored silently.
POST http://{{hostnport}}/api/index.php/restplus/v1/thirdparties
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "nom": "Nowhere Customer {{runid}}",
  "country_code": "ZZ"
}
HTTP 400
[Asserts]
body contains "country_code"
body not contains "xdebug-error"

# The exact-match filters still operate on the same fields.
GET http://{{hostnport}}/api/index.php/restplus/v1/thirdparties?ref_ext=mirror-{{runid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count == 1
jsonpath "$.data[0].id" == {{mirror_id}}

GET http://{{hostnport}}/api/index.php/restplus/v1/thirdparties?vat=FR12345678901
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count == 1
jsonpath "$.data[0].id" == {{mirror_id}}

# Cleanup: the fresh thirdparty has no invoice or order, so it deletes.
DELETE http://{{hostnport}}/api/index.php/restplus/v1/thirdparties/{{mirror_id}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.deleted" == true
body not contains "xdebug-error"
