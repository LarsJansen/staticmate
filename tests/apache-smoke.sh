#!/usr/bin/env bash
# Run only on a disposable Ubuntu runner. This starts local Apache and PHP-FPM.
set -euo pipefail
trap 'echo "Apache smoke test failed at line $LINENO"; sudo journalctl -u apache2 -u php8.3-fpm -n 35 --no-pager || true; sudo tail -n 30 /var/log/apache2/*error.log || true' ERR

tls=$(mktemp -d)
port=18443
openssl req -new -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=www.example.com \
  -addext 'subjectAltName=DNS:www.example.com,DNS:mate.example.com' \
  -keyout "$tls/key.pem" -out "$tls/cert.pem" 2>/dev/null
# Apache's systemd service has a private /tmp.
apache_tls=/etc/apache2/staticmate-smoke-tls
sudo install -d -m 0755 "$apache_tls"
sudo install -m 0644 "$tls/cert.pem" "$apache_tls/cert.pem"
sudo install -m 0600 "$tls/key.pem" "$apache_tls/key.pem"

sudo adduser --system --group --no-create-home staticmate
sudo install -d -m 0755 -o "$(id -un)" -g "$(id -gn)" /opt/staticmate
sudo install -d -m 0755 /srv/www/example
sudo install -d -m 0700 -o staticmate -g staticmate /srv/staticmate-state
(
  umask 022
  cp -R src public bin composer.json composer.lock /opt/staticmate/
  cd /opt/staticmate
  composer install --no-dev --prefer-dist --no-interaction --no-plugins --no-scripts
  cat > preview-template.html <<'HTML'
<!doctype html><html><head><title>{{title}}</title></head>
<body><main id="article">{{content}}</main></body></html>
HTML
)
sudo chown root:staticmate /opt/staticmate/public/index.php
sudo chmod 0640 /opt/staticmate/public/index.php
sudo -u www-data test ! -r /opt/staticmate/public/index.php
sudo -u staticmate test -r /opt/staticmate/public/index.php
sudo -u staticmate test ! -w /opt/staticmate/vendor/league/commonmark
sudo cp -R tests/fixtures/broadsheet/. /srv/www/example/
printf '%s\n' '<?php echo "MOD_PHP_MUST_NOT_RUN";' | sudo tee /srv/www/example/execution-test.php >/dev/null
sudo chgrp staticmate /srv/www/example /srv/www/example/articles
sudo chmod g+w /srv/www/example /srv/www/example/articles

sudo tee /etc/php/8.3/fpm/pool.d/staticmate.conf >/dev/null <<'FPM'
[staticmate]
user = staticmate
group = staticmate
listen = /run/php/staticmate.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 2
FPM

echo "Listen 127.0.0.1:$port https" | sudo tee /etc/apache2/ports.conf >/dev/null
sudo a2dissite 000-default
sed -E "s|\*:443|127.0.0.1:$port|; s|/etc/letsencrypt/live/[^/]+/fullchain.pem|$apache_tls/cert.pem|; s|/etc/letsencrypt/live/[^/]+/privkey.pem|$apache_tls/key.pem|" \
  apache.example.conf | sudo tee /etc/apache2/sites-available/staticmate-test.conf >/dev/null
sudo a2dismod mpm_event || true
sudo a2enmod mpm_prefork php8.3
sudo a2enmod alias dir headers ssl proxy proxy_fcgi setenvif
sudo a2ensite staticmate-test
sudo apache2ctl configtest
sudo systemctl restart php8.3-fpm apache2

# Render in the same pool and under the same account as the web service.
fpm_smoke() {
  sudo env -i SCRIPT_FILENAME=/opt/staticmate/bin/deployment-smoke.php \
    SCRIPT_NAME=/deployment-smoke.php REQUEST_METHOD=GET "STATICMATE_LOCAL_SMOKE=$1" \
    /usr/bin/cgi-fcgi -bind -connect /run/php/staticmate.sock </dev/null |
    tr -d '\r'
}
[[ $(fpm_smoke 0) == *'Status: 404'* ]]
commonmark=/opt/staticmate/vendor/league/commonmark
commonmark_mode=$(stat -c %a "$commonmark")
sudo chmod 0700 "$commonmark"
unreadable=$(fpm_smoke 1)
sudo chmod "$commonmark_mode" "$commonmark"
[[ $unreadable == *'Status: 500'* && $unreadable == *'failed during: load Composer and CommonMark.'* ]]
fpm_smoke 1 | grep -Fx 'StaticMate Markdown preview smoke test passed.'
sudo -u staticmate php /opt/staticmate/bin/deployment-smoke.php
sudo test -z "$(sudo find /srv/staticmate-state -mindepth 1 -print -quit)"

token=$(openssl rand -hex 32)
owner_password='staticmate-oauth-smoke-owner'
owner_hash=$(printf %s "$owner_password" | php -r '$p=stream_get_contents(STDIN); echo password_hash($p, PASSWORD_DEFAULT);')
client_id='staticmate-chatgpt-smoke'
callback='https://chatgpt.com/connector_platform_oauth_redirect'
web() {
  curl --silent --show-error --noproxy '*' --cacert "$tls/cert.pem" \
    --resolve "www.example.com:$port:127.0.0.1" --resolve "mate.example.com:$port:127.0.0.1" "$@"
}

site="https://www.example.com:$port"
[[ $(web -o /dev/null -w '%{http_code}' "$site/execution-test.php") == 403 ]]
for host in www.example.com mate.example.com; do
  prefix=
  if [[ $host == www.example.com ]]; then prefix=/_staticmate; fi
  service_origin="https://$host:$port"
  endpoint="$service_origin$prefix"
  jq --arg site "$site" --arg url "https://$host:$port" --arg prefix "$prefix" --arg token "$token" \
    --arg client "$client_id" --arg callback "$callback" --arg owner_hash "$owner_hash" \
    '.site_url=$site | .service_url=$url | .service_path_prefix=$prefix | .mcp_token=$token
      | .oauth={client_id:$client,redirect_uris:[$callback],owner_password_hash:$owner_hash,read_scope:"staticmate:read",write_scope:"staticmate:write"}' \
    config.example.json > "$tls/config.json"
  sudo install -m 0640 -o root -g staticmate "$tls/config.json" /opt/staticmate/config.json
  edit_policy=()
  if ! sudo -u staticmate test -f /srv/staticmate-state/site.json; then
    edit_policy=(--add-editable articles/welcome.html)
  fi
  sudo -u staticmate env STATICMATE_CONFIG=/opt/staticmate/config.json php /opt/staticmate/bin/configure-site.php \
    --article-directory '' --images-directory articles --template-file /opt/staticmate/preview-template.html "${edit_policy[@]}" --apply >/dev/null

  [[ $(web -o /dev/null -w '%{http_code}' "$endpoint/mcp") == 401 ]]
  [[ $(web -o /dev/null -w '%{http_code}' "$endpoint/config.json") == 404 ]]
  [[ $(web -o /dev/null -w '%{http_code}' "$endpoint/deployment-smoke.php") == 404 ]]
  protected_path="/.well-known/oauth-protected-resource$prefix/mcp"
  metadata_path="/.well-known/oauth-authorization-server$prefix"
  web --fail "https://$host:$port$protected_path" | jq -e --arg resource "$endpoint/mcp" --arg issuer "$endpoint" \
    '.resource == $resource and .authorization_servers == [$issuer] and .scopes_supported == ["staticmate:read","staticmate:write"]' >/dev/null
  web --fail "https://$host:$port$metadata_path" | jq -e --arg issuer "$endpoint" \
    '.issuer == $issuer and .code_challenge_methods_supported == ["S256"] and .token_endpoint_auth_methods_supported == ["none"]
      and .authorization_response_iss_parameter_supported == true and (has("registration_endpoint") | not)' >/dev/null
  if [[ $host == www.example.com ]]; then
    [[ $(web -o /dev/null -w '%{http_code}' "https://$host:$port/.well-known/unrelated") == 404 ]]
  fi
  rpc() {
    web --fail "$endpoint/mcp" -H "Authorization: Bearer $token" -H 'Content-Type: application/json' \
      -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' --data "$1"
  }
  rpc '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}' \
    | jq -e '.result.serverInfo.name == "StaticMate"' >/dev/null
  rpc '{"jsonrpc":"2.0","method":"notifications/initialized"}' >/dev/null
  tools=$(rpc '{"jsonrpc":"2.0","id":2,"method":"tools/list"}')
  jq -e 'all(.result.tools[] | select(has("_meta")); ._meta | type == "object")' <<< "$tools" >/dev/null
  jq -e '[.result.tools[].name] as $names | ($names | length) == 11
    and ($names | index("configure_site") | not) and ($names | index("publish") | not) and ($names | index("rollback") | not)
    and ($names | index("request_publication")) and ($names | index("request_rollback")) and ($names | index("edit_article"))
    and (.result.tools[] | select(.name == "upload_image") | ._meta["openai/fileParams"] == ["file"])' <<< "$tools" >/dev/null
  markdown_url=$(rpc '{"jsonrpc":"2.0","id":19,"method":"tools/call","params":{"name":"create_preview","arguments":{"articlePath":"markdown-example/index.html","title":"Example & preview","markdown":"**Markdown over MCP**"}}}' \
    | jq -er '.result.structuredContent.previewUrl')
  markdown_preview=$(web --fail "$markdown_url")
  grep -F '<title>Example &amp; preview</title>' <<< "$markdown_preview" >/dev/null
  grep -F '<main id="article"><p><strong>Markdown over MCP</strong></p>' <<< "$markdown_preview" >/dev/null
  test ! -e /srv/www/example/markdown-example
  edit_draft=$(rpc '{"jsonrpc":"2.0","id":20,"method":"tools/call","params":{"name":"edit_article","arguments":{"articlePath":"articles/welcome.html"}}}' | jq -ec '.result.structuredContent')
  edit_id=$(jq -er '.id' <<< "$edit_draft")
  edit_change=$(jq -cn --arg id "$edit_id" '{jsonrpc:"2.0",id:21,method:"tools/call",params:{name:"update_preview",arguments:{id:$id,patches:[{find:"<h1>Welcome</h1>",replace:"<h1>Updated welcome</h1>"}]}}}')
  edit_revision=$(rpc "$edit_change" | jq -er '.result.structuredContent.revision')
  edit_request=$(rpc "$(jq -cn --arg id "$edit_id" --arg revision "$edit_revision" '{jsonrpc:"2.0",id:22,method:"tools/call",params:{name:"request_publication",arguments:{id:$id,revision:$revision}}}')" | jq -ec '.result.structuredContent')
  web --fail "$site/articles/welcome.html" | grep -F '<h1>Welcome</h1>' >/dev/null
  edit_url=$(jq -er '.reviewUrl' <<< "$edit_request")
  edit_cookies="$tls/edit-$host.txt"
  edit_review=$(web --fail --cookie-jar "$edit_cookies" "$edit_url")
  grep -F 'update to existing article' <<< "$edit_review" >/dev/null
  edit_csrf=$(grep -o 'name="csrf" value="[^"]*"' <<< "$edit_review" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')
  web --fail --cookie "$edit_cookies" -H "Origin: $service_origin" --data-urlencode "csrf=$edit_csrf" --data-urlencode "password=$owner_password" "$edit_url" | grep -F '<h1>Published</h1>' >/dev/null
  web --fail "$site/articles/welcome.html" | grep -F '<h1>Updated welcome</h1>' >/dev/null
  edit_undo=$(rpc "$(jq -cn --arg id "$edit_id" '{jsonrpc:"2.0",id:23,method:"tools/call",params:{name:"request_rollback",arguments:{publicationId:$id}}}')" | jq -er '.result.structuredContent.reviewUrl')
  edit_review=$(web --fail --cookie-jar "$edit_cookies" "$edit_undo")
  edit_csrf=$(grep -o 'name="csrf" value="[^"]*"' <<< "$edit_review" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')
  web --fail --cookie "$edit_cookies" -H "Origin: $service_origin" --data-urlencode "csrf=$edit_csrf" --data-urlencode "password=$owner_password" "$edit_undo" | grep -F '<h1>Rolled back</h1>' >/dev/null
  web --fail "$site/articles/welcome.html" | grep -F '<h1>Welcome</h1>' >/dev/null
  draft=$(rpc '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"create_preview","arguments":{"articlePath":"new-article/index.html","html":"<!doctype html><html><head><title>Smoke</title><link rel=\"stylesheet\" href=\"../paper.css\"></head><body><a href=\"#details\">Details</a><p id=\"details\">Smoke test</p></body></html>"}}}' \
    | jq -ec '.result.structuredContent')
  preview=$(jq -er '.previewUrl' <<< "$draft")
  [[ $(web -o /dev/null -w '%{http_code}' "$preview") == 200 ]]
  preview_html=$(web --fail "$preview")
  grep -F "<base href=\"$site/new-article/\">" <<< "$preview_html" >/dev/null
  grep -F "href=\"$preview#details\"" <<< "$preview_html" >/dev/null
  web --fail "$site/paper.css" | grep -F 'Georgia'
  png_base64='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
  upload_call=$(jq -cn --arg id "$(jq -r '.id' <<< "$draft")" --arg base64 "$png_base64" \
    '{jsonrpc:"2.0",id:4,method:"tools/call",params:{name:"upload_image",arguments:{id:$id,base64:$base64}}}')
  image=$(rpc "$upload_call" | jq -ec '.result.structuredContent')
  image_preview=$(jq -er '.previewUrl' <<< "$image")
  image_headers="$tls/image-preview-$host.headers"
  web --fail -D "$image_headers" -o /dev/null "$image_preview"
  grep -qi '^Content-Type: image/png' "$image_headers"
  grep -qi '^Cache-Control:.*no-store' "$image_headers"
  grep -qi '^X-Content-Type-Options: nosniff' "$image_headers"
  publish=$(jq -cn --arg id "$(jq -r '.id' <<< "$draft")" --arg revision "$(jq -r '.revision' <<< "$image")" \
    --arg image_id "$(jq -r '.imageId' <<< "$image")" \
    '{jsonrpc:"2.0",id:5,method:"tools/call",params:{name:"request_publication",arguments:{id:$id,revision:$revision,imageIds:[$image_id]}}}')
  publication_request=$(rpc "$publish" | jq -ec '.result.structuredContent')
  review_url=$(jq -er '.reviewUrl' <<< "$publication_request")
  approval_cookies="$tls/approval-$host.txt"
  review_headers="$tls/review-$host.headers"
  review_html=$(web --fail -D "$review_headers" --cookie-jar "$approval_cookies" "$review_url")
  csrf=$(grep -o 'name="csrf" value="[^"]*"' <<< "$review_html" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')
  review_asset=$(grep -o 'src="[^"]*/asset/[a-f0-9]*"' <<< "$review_html" | head -1 | sed -E 's/src="([^"]*)"/\1/')
  [[ -n $csrf && -n $review_asset ]]
  grep -qi '^Cache-Control:.*no-store' "$review_headers"
  grep -qi '^X-Robots-Tag:.*noindex' "$review_headers"
  web --fail -o /dev/null "$service_origin$review_asset"
  approval_html=$(web --fail --cookie "$approval_cookies" -H "Origin: $service_origin" \
    --data-urlencode "csrf=$csrf" --data-urlencode "password=$owner_password" "$review_url")
  grep -F '<h1>Published</h1>' <<< "$approval_html" >/dev/null
  web --fail "$site/new-article/" | grep -F '<p id="details">Smoke test</p>'
  image_path=$(jq -er '.path' <<< "$image")
  web --fail "$site/$image_path" >/dev/null
  rollback=$(jq -cn --arg publication_id "$(jq -r '.id' <<< "$draft")" \
    '{jsonrpc:"2.0",id:6,method:"tools/call",params:{name:"request_rollback",arguments:{publicationId:$publication_id}}}')
  rollback_request=$(rpc "$rollback" | jq -ec '.result.structuredContent')
  rollback_url=$(jq -er '.reviewUrl' <<< "$rollback_request")
  rollback_cookies="$tls/rollback-$host.txt"
  rollback_html=$(web --fail --cookie-jar "$rollback_cookies" "$rollback_url")
  rollback_csrf=$(grep -o 'name="csrf" value="[^"]*"' <<< "$rollback_html" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')
  web --fail --cookie "$rollback_cookies" -H "Origin: $service_origin" \
    --data-urlencode "csrf=$rollback_csrf" --data-urlencode "password=$owner_password" "$rollback_url" \
    | grep -F '<h1>Rolled back</h1>' >/dev/null
  [[ ! -d /srv/www/example/new-article ]]
  [[ ! -e /srv/www/example/$image_path ]]

  verifier=$(printf 'v%.0s' {1..64})
  challenge=$(printf %s "$verifier" | openssl dgst -sha256 -binary | openssl base64 -A | tr '+/' '-_' | tr -d '=')
  authorize_code() {
    local scopes=$1 suffix=$2 state=$3
    local cookie_jar="$tls/cookies-$host-$suffix.txt"
    local login_html login_csrf consent_html consent_csrf callback_headers location code
    login_html=$(web --get --cookie-jar "$cookie_jar" \
      --data-urlencode 'response_type=code' --data-urlencode "client_id=$client_id" --data-urlencode "redirect_uri=$callback" \
      --data-urlencode "resource=$endpoint/mcp" --data-urlencode "scope=$scopes" \
      --data-urlencode "state=$state" --data-urlencode "code_challenge=$challenge" --data-urlencode 'code_challenge_method=S256' \
      "$endpoint/oauth/authorize")
    login_csrf=$(grep -o 'name="csrf" value="[^"]*"' <<< "$login_html" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')
    [[ -n $login_csrf ]]
    consent_html=$(web --cookie "$cookie_jar" --cookie-jar "$cookie_jar" --data-urlencode 'action=login' \
      --data-urlencode "csrf=$login_csrf" --data-urlencode "password=$owner_password" "$endpoint/oauth/authorize")
    consent_csrf=$(grep -o 'name="csrf" value="[^"]*"' <<< "$consent_html" | head -1 | sed -E 's/.*value="([^"]*)"/\1/')
    grep -F 'Publication and rollback still require explicit approval.' <<< "$consent_html" >/dev/null
    [[ -n $consent_csrf ]]
    callback_headers="$tls/callback-$host-$suffix.headers"
    web --cookie "$cookie_jar" --cookie-jar "$cookie_jar" -D "$callback_headers" -o /dev/null \
      --data-urlencode 'action=allow' --data-urlencode "csrf=$consent_csrf" "$endpoint/oauth/authorize"
    location=$(awk 'BEGIN{IGNORECASE=1} /^Location:/{sub(/^Location:[[:space:]]*/,""); sub(/\r$/,""); print; exit}' "$callback_headers")
    code=$(php -r '$q=[]; parse_str((string)parse_url(trim(stream_get_contents(STDIN)), PHP_URL_QUERY), $q); echo $q["code"] ?? "";' <<< "$location")
    [[ -n $code && $location == *"state=$state"* && $location == *"iss="* ]]
    printf %s "$code"
  }

  read_code=$(authorize_code 'staticmate:read' read-only apache-read-only)
  read_tokens=$(web --fail --data-urlencode 'grant_type=authorization_code' --data-urlencode "code=$read_code" \
    --data-urlencode "client_id=$client_id" --data-urlencode "redirect_uri=$callback" --data-urlencode "resource=$endpoint/mcp" \
    --data-urlencode "code_verifier=$verifier" "$endpoint/oauth/token")
  read_access=$(jq -er '.access_token' <<< "$read_tokens")
  read_refresh=$(jq -er '.refresh_token' <<< "$read_tokens")
  web --fail "$endpoint/mcp" -H "Authorization: Bearer $read_access" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' \
    --data '{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"inspect_site","arguments":{}}}' \
    | jq -e '.result.structuredContent.entries | type == "array"' >/dev/null
  web --fail "$endpoint/mcp" -H "Authorization: Bearer $read_access" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' \
    --data '{"jsonrpc":"2.0","id":7,"method":"tools/list"}' \
    | jq -e '.result.tools[] | select(.name == "request_publication") | (.securitySchemes == ._meta.securitySchemes)
      and (.securitySchemes[0].scopes == ["staticmate:read","staticmate:write"])' >/dev/null
  denied=$(web --fail "$endpoint/mcp" -H "Authorization: Bearer $read_access" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' \
    --data '{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"request_publication","arguments":{"id":"00000000000000000000000000000000","revision":"0000000000000000000000000000000000000000000000000000000000000000"}}}')
  jq -e '.result.isError == true and (.result._meta["mcp/www_authenticate"][0]
    | contains("scope=\"staticmate:read staticmate:write\""))' <<< "$denied" >/dev/null
  escalation_status=$(web -o "$tls/escalation-$host.json" -w '%{http_code}' --data-urlencode 'grant_type=refresh_token' \
    --data-urlencode "refresh_token=$read_refresh" --data-urlencode "client_id=$client_id" --data-urlencode "resource=$endpoint/mcp" \
    --data-urlencode 'scope=staticmate:read staticmate:write' "$endpoint/oauth/token")
  [[ $escalation_status == 400 ]]
  jq -e '.error == "invalid_grant"' "$tls/escalation-$host.json" >/dev/null

  code=$(authorize_code 'staticmate:read staticmate:write' step-up apache-step-up)
  oauth_tokens=$(web --fail --data-urlencode 'grant_type=authorization_code' --data-urlencode "code=$code" \
    --data-urlencode "client_id=$client_id" --data-urlencode "redirect_uri=$callback" --data-urlencode "resource=$endpoint/mcp" \
    --data-urlencode "code_verifier=$verifier" "$endpoint/oauth/token")
  access=$(jq -er '.access_token' <<< "$oauth_tokens")
  refresh=$(jq -er '.refresh_token' <<< "$oauth_tokens")
  web --fail "$endpoint/mcp" -H "Authorization: Bearer $access" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' -H 'MCP-Protocol-Version: 2025-11-25' \
    --data '{"jsonrpc":"2.0","id":9,"method":"tools/call","params":{"name":"create_preview","arguments":{"articlePath":"oauth-write-check.html","html":"<!doctype html><html><head><title>OAuth</title></head><body></body></html>"}}}' \
    | jq -e '.result.isError == false and .result.structuredContent.id != null' >/dev/null
  rotated=$(web --fail --data-urlencode 'grant_type=refresh_token' --data-urlencode "refresh_token=$refresh" \
    --data-urlencode "client_id=$client_id" --data-urlencode "resource=$endpoint/mcp" \
    --data-urlencode 'scope=staticmate:read staticmate:write' "$endpoint/oauth/token")
  rotated_access=$(jq -er '.access_token' <<< "$rotated")
  replay_status=$(web -o "$tls/replay-$host.json" -w '%{http_code}' --data-urlencode 'grant_type=refresh_token' \
    --data-urlencode "refresh_token=$refresh" --data-urlencode "client_id=$client_id" --data-urlencode "resource=$endpoint/mcp" "$endpoint/oauth/token")
  [[ $replay_status == 400 ]]
  jq -e '.error == "invalid_grant"' "$tls/replay-$host.json" >/dev/null
  [[ $(web -o /dev/null -w '%{http_code}' "$endpoint/mcp" -H "Authorization: Bearer $rotated_access" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' --data '{"jsonrpc":"2.0","id":7,"method":"tools/list"}') == 401 ]]
  echo "PASS Apache HTTPS layout at $endpoint"
done

# The public site remains available while StaticMate fails closed if FastCGI
# is accidentally disabled. The PHP source is not readable by www-data.
sudo a2dismod proxy_fcgi
sudo systemctl restart apache2
[[ $(web -o /dev/null -w '%{http_code}' "https://mate.example.com:$port/mcp") == 503 ]]
[[ $(web -o /dev/null -w '%{http_code}' "https://www.example.com:$port/_staticmate/mcp") == 503 ]]
[[ $(web -o /dev/null -w '%{http_code}' "https://mate.example.com:$port/index.php") == 503 ]]
[[ $(web -o /dev/null -w '%{http_code}' "https://www.example.com:$port/_staticmate/index.php") == 503 ]]
[[ $(web -o /dev/null -w '%{http_code}' "$site/execution-test.php") == 403 ]]
web --fail "$site/paper.css" | grep -F 'Georgia'
sudo a2enmod proxy_fcgi
sudo systemctl restart apache2
