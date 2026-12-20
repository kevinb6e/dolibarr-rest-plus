# test/hurl/api/restplus/17_contacts.hurl
# Tests for the Restplus contact endpoints (list, read, create, update, delete).
# Preconditions: the restplus module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey, dolapikey_restricted, socid and
#   runid variables. The thirdparty with id {{socid}} must exist and be
#   readable by the API key user. The runid variable keeps ref_ext values
#   and idempotency keys unique across reruns on a kept instance.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN LOCALLY. Verified live on Dolibarr 20.0.4 (php8.2 image)
#   through the docker harness of test/docker/, together with the whole
#   suite (8 files, 117 requests, all green). Not yet run on 24.0.

# A zero match list answers 200 with an empty data array.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts?ref_ext=no-such-ref-{{runid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count == 0
jsonpath "$.meta.paging.total" == 0
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# An array filter is rejected, not cast to the string "Array".
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts?ref_ext[]=x
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "ref_ext"
body not contains "xdebug-error"

# A non numeric thirdparty_id is rejected.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts?thirdparty_id=abc
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "thirdparty_id"
body not contains "xdebug-error"

# Sortfield outside the whitelist is rejected before it reaches SQL.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts?sortfield=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortfield"
body not contains "xdebug-error"

# The thirdparty filter answers 200, whether the page is empty or not.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts?thirdparty_id={{socid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" exists
body not contains "xdebug-error"

# Create without lastname is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "firstname": "NoLast"
}
HTTP 400
[Asserts]
body contains "lastname"
body not contains "xdebug-error"

# Create with an unknown field is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "lastname": "Doe",
  "bogus": 1
}
HTTP 400
[Asserts]
body contains "bogus"
body not contains "xdebug-error"

# Create toward a nonexistent thirdparty returns 404.
POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": 999999999,
  "lastname": "Doe"
}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Happy path: the create round-trips every serialized field.
POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "lastname": "Doe",
  "firstname": "Jane",
  "email": "jane-{{runid}}@acme.example",
  "phone_pro": "+33100000001",
  "phone_mobile": "+33600000001",
  "ref_ext": "ci-{{runid}}-contact"
}
HTTP 201
[Captures]
contactid: jsonpath "$.id"
[Asserts]
jsonpath "$.lastname" == "Doe"
jsonpath "$.firstname" == "Jane"
jsonpath "$.email" == "jane-{{runid}}@acme.example"
jsonpath "$.phone_pro" == "+33100000001"
jsonpath "$.phone_mobile" == "+33600000001"
jsonpath "$.socid" == {{socid}}
jsonpath "$.ref_ext" == "ci-{{runid}}-contact"
body not contains "xdebug-error"
body not contains "Warning:"

# The ref_ext filter finds the created contact (search before create).
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts?ref_ext=ci-{{runid}}-contact
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data[0].id" == {{contactid}}
jsonpath "$.data[0].lastname" == "Doe"

# The email filter finds the created contact.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts?email=jane-{{runid}}@acme.example
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data[0].id" == {{contactid}}

# The single read returns the same shape.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts/{{contactid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{contactid}}
jsonpath "$.ref_ext" == "ci-{{runid}}-contact"
jsonpath "$.socid" == {{socid}}

# A nonexistent contact returns 404.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Update round-trips the changed fields and keeps the untouched ones.
PUT http://{{hostnport}}/api/index.php/restplus/v1/contacts/{{contactid}}
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "firstname": "Janet",
  "phone_perso": "+33100000002"
}
HTTP 200
[Asserts]
jsonpath "$.firstname" == "Janet"
jsonpath "$.phone_perso" == "+33100000002"
jsonpath "$.lastname" == "Doe"
jsonpath "$.ref_ext" == "ci-{{runid}}-contact"
body not contains "xdebug-error"

# Update with an unknown field is rejected.
PUT http://{{hostnport}}/api/index.php/restplus/v1/contacts/{{contactid}}
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "bogus": 1
}
HTTP 400
[Asserts]
body contains "bogus"
body not contains "xdebug-error"

# Update toward a nonexistent thirdparty returns 404.
PUT http://{{hostnport}}/api/index.php/restplus/v1/contacts/{{contactid}}
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": 999999999
}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Idempotency: the first request with a key creates, a retry with the
# same key and payload replays the stored response.
POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-contact-idem
Content-Type: application/json
{
  "socid": {{socid}},
  "lastname": "Idem",
  "ref_ext": "ci-{{runid}}-idem"
}
HTTP 201
[Captures]
idem_contactid: jsonpath "$.id"

POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-contact-idem
Content-Type: application/json
{
  "socid": {{socid}},
  "lastname": "Idem",
  "ref_ext": "ci-{{runid}}-idem"
}
HTTP 201
[Asserts]
header "X-Restplus-Idempotent-Replay" == "true"
jsonpath "$.id" == {{idem_contactid}}

# Idempotency: the same key with a different payload is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-contact-idem
Content-Type: application/json
{
  "socid": {{socid}},
  "lastname": "Changed"
}
HTTP 422
[Asserts]
body contains "Idempotency"
body not contains "xdebug-error"

# Rights: an API key without the contact read right is refused on the list.
GET http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey_restricted}}
HTTP 403
[Asserts]
body contains "rights"
body not contains "xdebug-error"

# Rights: an API key without the contact create right is refused on the create.
POST http://{{hostnport}}/api/index.php/restplus/v1/contacts
DOLAPIKEY: {{dolapikey_restricted}}
Content-Type: application/json
{
  "socid": {{socid}},
  "lastname": "Doe"
}
HTTP 403
[Asserts]
body contains "rights"
body not contains "xdebug-error"

# Delete removes the contact, and the read then answers 404.
DELETE http://{{hostnport}}/api/index.php/restplus/v1/contacts/{{contactid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{contactid}}
jsonpath "$.deleted" == true
body not contains "xdebug-error"

GET http://{{hostnport}}/api/index.php/restplus/v1/contacts/{{contactid}}
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"

# Cleanup of the idempotent contact created above.
DELETE http://{{hostnport}}/api/index.php/restplus/v1/contacts/{{idem_contactid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.deleted" == true
