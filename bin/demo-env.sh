# Helpers for the Build 3 demo (docs/DEMO_SCRIPT.md). Use:  source bin/demo-env.sh
# Works in zsh and bash. Needs curl and php. B is the API address: B=http://localhost:8081 source bin/demo-env.sh to change it.
B=${B:-http://localhost:8080}
H='Content-Type: application/json'

# tok pat  -> prints a login token for pat@example.com (password: pat-demo-2026); names: rita, pat, sam, admin
tok() {
  curl -s -X POST "$B/v1/auth/login" -H "$H" -d "{\"email\":\"$1@example.com\",\"password\":\"$1-demo-2026\"}" \
    | php -r '$j = json_decode(stream_get_contents(STDIN)); echo $j->token ?? "";'
}

# ... | pp  -> pretty-prints JSON
pp() { php -r '$t = stream_get_contents(STDIN); $j = json_decode($t); echo $j === null ? $t : json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";'; }

# ... | rid  -> prints the requestId of an error answer (to search the log)
rid() { php -r '$j = json_decode(stream_get_contents(STDIN)); echo $j->error->requestId ?? "";'; }

echo "demo helpers ready: B=$B   tok NAME   pp   rid"
