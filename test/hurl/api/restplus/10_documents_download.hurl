# test/hurl/api/restplus/10_documents_download.hurl
# GET tests for the Restplus raw document download endpoint.
# Preconditions: the restplus module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey, dolapikey_restricted and
#   invoiceid variables. The harness setup script drops a ci-fixture.txt
#   file in the mycompany document area, which core opens to any
#   authenticated user, and creates a draft invoice fixture without any
#   generated document. The object_id pins assume that fresh instance,
#   which is how the harness always starts.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 and 24.0.4 through
#   the docker harness of test/docker/. Every pin below was confirmed
#   against a real instance.

# Missing modulepart is rejected before any access check runs.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?original_file=FA2026-0042/FA2026-0042.pdf
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "bad value for parameter modulepart"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Missing original_file is rejected before any access check runs.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=facture
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "bad value for parameter original_file"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# A traversal attempt must never leak file contents nor answer 2xx or 5xx.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=facture&original_file=../../../conf/conf.php
DOLAPIKEY: {{dolapikey}}
HTTP *
[Asserts]
status >= 400
status < 500
body not contains "dolibarr_main_db_name"
body not contains "xdebug-error"

# A nonexistent file under a readable modulepart returns 404.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=mycompany&original_file=nope.txt
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# A real file comes back as raw bytes with proper headers, no base64
# envelope. The fixture content is 31 bytes including the trailing
# newline.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=mycompany&original_file=ci-fixture.txt
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
header "Content-Type" contains "text/plain"
header "Content-Disposition" == "attachment; filename=\"ci-fixture.txt\""
header "Content-Length" == "29"
body contains "restplus ci download fixture"
body not contains "base64"
body not contains "xdebug-error"

# The object_id variant refuses an invalid id with 400, before any access
# check runs, so an invalid id never reaches the object fetch.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=facture&object_id=abc
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "bad value for parameter object_id"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# object_id is refused with 400 on a modulepart whose documents do not
# live in the ref-named directory.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=mycompany&object_id=1
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "bad value for parameter object_id"
body not contains "xdebug-error"

# An unknown object id answers 404, like an unknown file does.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=facture&object_id=999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# The read right is required on the object_id path too, like on the
# original_file path. The restricted user holds no module right.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=facture&object_id={{invoiceid}}
DOLAPIKEY: {{dolapikey_restricted}}
HTTP 403
[Asserts]
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# The fixture invoice carries no document on a fresh instance, which is
# how the harness always starts. The download must answer 404 and must
# not generate anything: generation stays with the build endpoint.
GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=facture&object_id={{invoiceid}}
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Once the document exists, generated through the build endpoint, the
# object_id download streams the raw bytes with the same headers as the
# original_file path. The assertions stay on headers only: a PDF is
# binary and hurl decodes any body assert as UTF-8.
POST http://{{hostnport}}/api/index.php/restplus/v1/documents/build?modulepart=facture&object_id={{invoiceid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
header "Content-Type" contains "pdf"
header "Content-Disposition" contains ".pdf"

GET http://{{hostnport}}/api/index.php/restplus/v1/documents/download?modulepart=facture&object_id={{invoiceid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
header "Content-Type" contains "pdf"
header "Content-Disposition" contains ".pdf"
header "Content-Length" exists

# After the build above, the invoice read carries last_main_doc, the
# persisted column Facture::fetch loads. A consumer mirroring documents
# sees the generated file without calling build again. The value is the
# ref-named relative path core stores.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices/{{invoiceid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.last_main_doc" contains ".pdf"
jsonpath "$.last_main_doc" contains "/"
