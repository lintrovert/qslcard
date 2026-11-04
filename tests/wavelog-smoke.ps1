param([string]$BaseUrl = 'http://127.0.0.1:8090', [string]$AdminToken = '')
$ErrorActionPreference = 'Stop'
$headers = @{}
if ($AdminToken) { $headers['X-Admin-Token'] = $AdminToken }
$api = "$BaseUrl/backend/api"
function Require($ok, $message) { if (-not $ok) { throw $message } }
$page = (Invoke-RestMethod "$api/wavelog.php?resource=qso" -Headers $headers).data
Require ($page.rows.Count -gt 0) 'No QSOs available for integration test'
if ($page.meta.has_more) {
    $next = (Invoke-RestMethod "$api/wavelog.php?resource=qso&page=2" -Headers $headers).data
    Require ($next.meta.page -eq 2 -and $next.rows[0].id -ne $page.rows[0].id) 'Pagination failed'
}
$qso = $page.rows | Where-Object { -not $_.card_id } | Select-Object -First 1
Require ($null -ne $qso) 'No unlinked QSO on first page'
$id = $null
try {
    $payload = @{call_sign=$qso.call;sent_date='2026-10-29';address='LOCAL INTEGRATION TEST';wavelog_qso_id=$qso.id} | ConvertTo-Json
    $card = (Invoke-RestMethod "$api/cards.php" -Headers $headers -Method Post -ContentType 'application/json' -Body $payload).data
    $id = $card.id
    $filtered = (Invoke-RestMethod "$api/wavelog.php?resource=qso&callsign=$([uri]::EscapeDataString($qso.call))" -Headers $headers).data
    $linked = $filtered.rows | Where-Object { $_.id -eq $qso.id }
    Require ($linked.card_id -eq $id) 'Association not persisted'
    $status = 200
    try { $null = Invoke-RestMethod "$api/cards.php" -Headers $headers -Method Post -ContentType 'application/json' -Body $payload }
    catch { $status = [int]$_.Exception.Response.StatusCode }
    Require ($status -eq 409) 'Duplicate association accepted'
    $blocked = 200
    try { $null = Invoke-RestMethod "$api/wavelog.php?resource=qso" -Method Post -Headers $headers }
    catch { $blocked = [int]$_.Exception.Response.StatusCode }
    Require ($blocked -eq 405) 'Write request accepted by read-only proxy'
    $public = Invoke-RestMethod "$api/widgets.php"
    Require (-not (($public | ConvertTo-Json) -match 'wl2_')) 'Credential in public settings'
    Write-Output 'PASS: pagination, QSO association, duplicate protection, read-only API, public settings'
} finally {
    if ($id) { $null = Invoke-RestMethod "$api/cards.php?id=$id" -Headers $headers -Method Delete; Write-Output 'Local test card removed; Wavelog records unchanged' }
}
