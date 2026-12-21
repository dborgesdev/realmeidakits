$ErrorActionPreference = 'Stop'
$repoRoot = Split-Path -Parent $PSScriptRoot
Set-Location -LiteralPath $repoRoot

$branch = git branch --show-current
if ($LASTEXITCODE -ne 0 -or $branch -ne 'main') { throw 'Execute o release na branch main.' }
$status = git status --porcelain
if ($LASTEXITCODE -ne 0 -or $status) { throw 'A árvore de trabalho precisa estar limpa.' }
$commit = git rev-parse HEAD
if ($LASTEXITCODE -ne 0 -or $commit -notmatch '^[0-9a-f]{40}$') { throw 'Não foi possível confirmar o commit local.' }
$remote = git ls-remote --exit-code origin refs/heads/main
if ($LASTEXITCODE -ne 0 -or $remote -ne "$commit`trefs/heads/main") {
    throw 'O commit local precisa corresponder à main do GitHub.'
}

$plugin = Get-Content -Raw -LiteralPath 'wordpress/plugins/re-almeida-kits/re-almeida-kits.php'
$version = [regex]::Match($plugin, '(?m)^ \* Version: (\d+\.\d+\.\d+)\r?$').Groups[1].Value
if (!$version) { throw 'Não foi possível identificar a versão do plugin.' }
$output = Join-Path $repoRoot ".local-tools/releases/re-almeida-kits-$version"
if (Test-Path -LiteralPath $output) { throw "A pasta desta versão já existe: $output" }
$candidate = Join-Path $repoRoot ('.local-tools/releases/.candidate-' + [guid]::NewGuid())

pnpm typecheck
if ($LASTEXITCODE -ne 0) { throw 'Typecheck falhou.' }
pnpm lint
if ($LASTEXITCODE -ne 0) { throw 'Lint falhou.' }
& "$PSScriptRoot/package-plugin.ps1" -OutputDirectory $candidate
$zip = Join-Path $candidate 're-almeida-kits.zip'
$previousZip = $env:RAK_TEST_PLUGIN_ZIP
try {
    $env:RAK_TEST_PLUGIN_ZIP = $zip
    pnpm test
    if ($LASTEXITCODE -ne 0) { throw 'Os testes do código ou do pacote falharam.' }
} finally {
    $env:RAK_TEST_PLUGIN_ZIP = $previousZip
}

$finalStatus = git status --porcelain
if ($LASTEXITCODE -ne 0 -or $finalStatus) { throw 'A árvore mudou durante o empacotamento.' }
$finalCommit = git rev-parse HEAD
if ($LASTEXITCODE -ne 0 -or $finalCommit -ne $commit) { throw 'O commit mudou durante o empacotamento.' }
$checksum = ((Get-Content -Raw -LiteralPath "$zip.sha256") -split '\s+')[0]
if ($checksum -notmatch '^[0-9a-f]{64}$') { throw 'O checksum do pacote é inválido.' }
$manifest = [ordered]@{
    project = 'Re Almeida Kits'
    version = $version
    commit = $commit
    source = 'origin/main'
    builtAt = [DateTime]::UtcNow.ToString('o')
    clean = $true
    artifacts = @([ordered]@{
        name = 're-almeida-kits.zip'
        sha256 = $checksum
        destination = '/app/wp-content/plugins/re-almeida-kits/'
    })
} | ConvertTo-Json -Depth 4
[IO.File]::WriteAllText((Join-Path $candidate 'release.json'), $manifest + "`n")
$releaseRoot = (Resolve-Path -LiteralPath (Split-Path -Parent $output)).Path
$resolvedCandidate = (Resolve-Path -LiteralPath $candidate).Path
if ((Split-Path -Parent $resolvedCandidate) -ne $releaseRoot -or
    $releaseRoot -ne (Join-Path $repoRoot '.local-tools/releases').Replace('/', '\')) {
    throw 'O caminho do pacote precisa estar na pasta de releases do projeto.'
}
$output = Join-Path $releaseRoot (Split-Path -Leaf $output)
[IO.Directory]::Move($resolvedCandidate, $output)
Write-Output "Pacote definitivo: $(Join-Path $output 're-almeida-kits.zip')"
