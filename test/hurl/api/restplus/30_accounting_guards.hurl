# test/hurl/api/restplus/30_accounting_guards.hurl
# Pin accounting endpoint rights and array query parameter guards.

# No API key is rejected before the rights check.
GET http://{{hostnport}}/api/index.php/restplus/v1/accounting/journal-entries
HTTP 401
[Asserts]
body not contains "xdebug-error"

# A user without the ledger read right receives 403.
GET http://{{hostnport}}/api/index.php/restplus/v1/accounting/journal-entries
DOLAPIKEY: {{dolapikey_restricted}}
HTTP 403
[Asserts]
body contains "accounting"
body not contains "xdebug-error"

# Array query parameters are rejected with 400 on the raw input, before
# GETPOST sanitization (which would cast them to the string "Array").
# sortfield is forced to the aZ09comma filter by core GETPOST, which passes
# arrays through: before the guard this was a 500 TypeError, now a 400.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?sortfield%5B%5D=x
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortfield"
body not contains "xdebug-error"
body not contains "TypeError"

# active on tax-rates silently coerced "Array" to 0 before the guard (HTTP 200
# with a wrong filter); it must now be rejected with 400.
GET http://{{hostnport}}/api/index.php/restplus/v1/tax-rates?active%5B%5D=x
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "active"
body not contains "xdebug-error"
body not contains "TypeError"
