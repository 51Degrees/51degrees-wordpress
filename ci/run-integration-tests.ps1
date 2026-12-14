param (
    [Parameter(Mandatory)][string]$RepoName
)
$ErrorActionPreference = "Stop"
# A non-zero exit from a native command (php, wp-cli, zip or pip) stops the
# script, as $ErrorActionPreference covers only cmdlets. Where a non-zero exit
# is a result rather than a failure, the setting is turned off in its own
# scope with & { $PSNativeCommandUseErrorActionPreference = $false; ... }.
$PSNativeCommandUseErrorActionPreference = $true

# common-ci puts the organization secret _51DEGREES_RESOURCE_KEY_BESPOKE (a
# Cloud V5 bespoke key with IsCrawler + CrawlerUsage) into the environment
# under its own name before this runs. The PHP and Selenium tests read
# _51DEGREES_RESOURCE_KEY.
$resourceKey = $env:_51DEGREES_RESOURCE_KEY_BESPOKE
if (!$resourceKey) {
    Write-Host "::warning file=$($MyInvocation.ScriptName),line=$($MyInvocation.ScriptLineNumber),title=No Resource Key::No resource key was provided, so integration tests will not run."
    return
}
$env:_51DEGREES_RESOURCE_KEY = $resourceKey
# The Human Confidence tests also need a License Key valid for Human
# Confidence, from the secret _51DEGREES_LICENSE_KEY_BESPOKE. They are
# skipped without it.
$env:_51DEGREES_LICENSE_KEY = $env:_51DEGREES_LICENSE_KEY_BESPOKE
./php/run-integration-tests.ps1 -RepoName:$RepoName

$passed = 0
$failed = 0
function Test-WordPress ([Parameter(Position=0)][string]$name, [Parameter(Position=1)][scriptblock]$check) {
    try {
        if (& $check) {
            Write-Host "PASS: $name"
            ++$script:passed
        } else {
            Write-Host "FAIL: $name"
            ++$script:failed
        }
    } catch {
        Write-Host "FAIL: $name`n$_"
        ++$script:failed
    }
}

function Wait-Port ([int]$Port, [int]$Tries = 10) {
    for ($i=0; $i -lt $Tries; ++$i) {
        Start-Sleep 2
        if (Test-Connection localhost -TcpPort $Port) { return }
    }
    Write-Error "Port $Port is not up after $Tries tries"
}

Write-Host "=== Zipping the plugin"
$plugin = "$PWD/fiftyonedegrees.zip"
Push-Location package
zip -qr $plugin .
Pop-Location

Write-Host "=== Starting the database"
sudo systemctl start mysql.service

Write-Host "=== Installing wp-cli"
Invoke-WebRequest -OutFile 'wp-cli.phar' -Uri 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar' `
    -MaximumRetryCount 3 -RetryIntervalSec 10
$wp = "$PWD/wp-cli.phar"
php $wp --info

Write-Host "=== Downloading WordPress"
# A failed download is tried again, as a network error on the runner is the
# usual cause, and --force lets a retry overwrite a partly downloaded wp/.
for ($attempt = 1; ; ++$attempt) {
    try {
        php $wp core download --path=wp --force
        break
    } catch {
        if ($attempt -ge 3) { throw }
        Write-Host "WordPress download attempt $attempt failed, trying again in 10 seconds: $_"
        Start-Sleep 10
    }
}
Push-Location wp
try {
    Write-Host "=== Setting up the database"
    php $wp config create --dbname=wp --dbuser=root --dbpass=root
    php $wp db create

    Write-Host "Installing WordPress"
    $env:WORDPRESS_URL = "http://localhost:8080"
    php $wp config set WP_SITEURL $env:WORDPRESS_URL --type=constant
    php $wp config set WP_HOME $env:WORDPRESS_URL --type=constant
    php $wp core install --url=$env:WORDPRESS_URL --title="WP test" --admin_user=admin --admin_password=admin --admin_email=noreply@example.com --skip-email

    Write-Host "=== Installing the plugin"
    php $wp plugin install --activate $plugin
    php $wp option update fiftyonedegrees_resource_key $resourceKey

    [version]$phpVersion = (-split (php --version))[1]

    Test-WordPress "Plugin is listed as active" {
        $PSNativeCommandUseErrorActionPreference = $false
        php $wp plugin is-active fiftyonedegrees
        $LASTEXITCODE -eq 0
    }

    try {
        Write-Host "=== Starting the server"
        $serverStdout = "$PWD/php-server.stdout.log"
        $serverStderr = "$PWD/php-server.stderr.log"
        Remove-Item $serverStdout, $serverStderr -ErrorAction SilentlyContinue
        # wp-cli spawns `php -S` as a child process that does not inherit
        # parent -d directives, so raise max_execution_time by appending to
        # the loaded php.ini directly. Last directive wins on PHP ini parse.
        $phpIni = (php -r "echo php_ini_loaded_file();").Trim()
        Add-Content -Path $phpIni -Value "`nmax_execution_time=600"
        # The built-in server logs no line for a script that ends with exit,
        # as wp-login.php does, so a prepended file logs each request.
        Add-Content -Path $phpIni -Value "`nauto_prepend_file=$PSScriptRoot/integration-tests/request-log.php"
        # Start-Process with -RedirectStandard* writes straight to disk,
        # unlike PowerShell jobs, which drop native-process stderr.
        $server = Start-Process -FilePath "php" `
            -ArgumentList @("$wp", "server") `
            -RedirectStandardOutput $serverStdout `
            -RedirectStandardError $serverStderr `
            -PassThru -NoNewWindow

        Wait-Port -Port 8080

        # older PHP's built-in server doesn't handle this test well. Instead of
        # setting up a real webserver we disable the test on older PHP, for now.
        if ($phpVersion -ge [version]'8.4') {
            Test-WordPress "Settings page loads (HTTP 200)" {
                Invoke-WebRequest -Uri "$env:WORDPRESS_URL/wp-login.php" -Method Post -SessionVariable session `
                    -Body @{log = "admin"; pwd = "admin"; "wp-submit" = "Log In"; redirect_to = "/wp-admin/"}
                (Invoke-WebRequest -Uri "$env:WORDPRESS_URL/wp-admin/options-general.php?page=51Degrees" -WebSession $session).StatusCode -eq 200
            }
        }

        Test-WordPress "REST endpoint responds (HTTP 200)" {
            (Invoke-WebRequest -Uri "$env:WORDPRESS_URL/wp-json/fiftyonedegrees/v4/json" -Method POST).StatusCode -eq 200
        }

        Test-WordPress "51Degrees JavaScript snippet is injected into page" {
            (Invoke-WebRequest -Uri "$env:WORDPRESS_URL/" -Headers @{
                "User-Agent" = "Mozilla/5.0 (Linux; Android 10; SM-G973F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.120 Mobile Safari/537.36"
            }).Content -match "fiftyonedegrees-js"
        }

        Write-Host "=== Installing Selenium test prerequisites"
        $env:PYTHONPATH = "$PWD/.pythonpath"
        pip install -t $env:PYTHONPATH -r "$PSScriptRoot/integration-tests/requirements.txt"

        Write-Host "=== Running Selenium tests"
        Push-Location "$PSScriptRoot/integration-tests"
        try {
            # A pytest failure is a test result, not a script error. The
            # counter is raised outside the block, as inside & { } it would
            # change only a local copy.
            & { $PSNativeCommandUseErrorActionPreference = $false; python -m pytest }
            if ($LASTEXITCODE -ne 0) { ++$failed }
        } finally {
            Pop-Location
        }

        Write-Host "=== Running the WP Consent API browser tests"
        # Google Analytics with a test measurement ID, written into its
        # settings as the Google Analytics tab writes them once a property is
        # chosen. The first stage runs without the WP Consent API. The second
        # installs version 2.1.0 of it from WordPress.org and adds an
        # mu-plugin that sets its consent type to opt-in.
        php $wp option update fiftyonedegrees_ga_measurement_id G-CONSENTTEST
        php $wp eval '$gtag = new Fiftyonedegrees_Tracking_Gtag(); update_option(Options::GA_JS, $gtag->output_ga_tracking_code()); update_option(Options::ENABLE_GA, "enabled");'
        Push-Location "$PSScriptRoot/integration-tests"
        try {
            $env:_51DEGREES_CONSENT_API_STAGE = 'without-api'
            & { $PSNativeCommandUseErrorActionPreference = $false; python -m pytest test_consent_api.py }
            if ($LASTEXITCODE -ne 0) { ++$failed }
        } finally {
            Pop-Location
        }
        php $wp plugin install wp-consent-api --version=2.1.0 --activate
        New-Item -ItemType Directory -Force -Path wp-content/mu-plugins | Out-Null
        Copy-Item "$PSScriptRoot/integration-tests/mu-plugins/fiftyonedegrees-consent-optin.php" wp-content/mu-plugins/
        Push-Location "$PSScriptRoot/integration-tests"
        try {
            $env:_51DEGREES_CONSENT_API_STAGE = 'with-api'
            & { $PSNativeCommandUseErrorActionPreference = $false; python -m pytest test_consent_api.py }
            if ($LASTEXITCODE -ne 0) { ++$failed }
        } finally {
            Pop-Location
            Remove-Item Env:_51DEGREES_CONSENT_API_STAGE -ErrorAction SilentlyContinue
        }

    } finally {
        if ($server -and -not $server.HasExited) {
            Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue
            $server.WaitForExit(2000) | Out-Null
        }
        Write-Host "=== PHP built-in server stderr (request log + PHP errors/fatals) ==="
        if (Test-Path $serverStderr) { Get-Content $serverStderr | ForEach-Object { Write-Host $_ } }
        Write-Host "=== PHP built-in server stdout ==="
        if (Test-Path $serverStdout) { Get-Content $serverStdout | ForEach-Object { Write-Host $_ } }
        Write-Host "=== end PHP built-in server output ==="

        # The artifacts folder is uploaded to a public repository, where
        # secrets are not masked. The tests replace each key in what they
        # record. If a key, or its URL encoded form, is still in any file, the
        # folder is removed and the step fails. The check never prints a key.
        $artifacts = "$PSScriptRoot/../artifacts"
        if (Test-Path $artifacts) {
            $keys = Get-ChildItem Env: |
                Where-Object { $_.Name -like '_51DEGREES_*KEY*' -and $_.Value } |
                ForEach-Object { $_.Value; [uri]::EscapeDataString($_.Value) }
            $withKey = Get-ChildItem $artifacts -Recurse -File | Where-Object {
                $content = [IO.File]::ReadAllText($_.FullName, [Text.Encoding]::Latin1)
                $keys | Where-Object { $content.Contains($_) } | Select-Object -First 1
            }
            if ($withKey) {
                Remove-Item $artifacts -Recurse -Force
                Write-Host "::error::A 51Degrees key was found in $(@($withKey).Count) file(s) in the artifacts folder, so the folder was removed."
                ++$failed
            } else {
                Write-Host "No 51Degrees key in the $(@(Get-ChildItem $artifacts -Recurse -File).Count) file(s) in the artifacts folder."
            }
        }
    }
} finally {
    Pop-Location
}

Write-Host "Passed: $passed, Failed: $failed"
if ($failed -gt 0) {
    exit 1
}
