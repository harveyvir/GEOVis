# Binary TCP transport for the WSL CDP bridge. Uses only built-in .NET.
param(
    [Parameter(Mandatory = $true)][ValidateRange(1, 65535)][int]$Port,
    [switch]$Inspect,
    [string]$ProfileDir
)
$ErrorActionPreference = 'Stop'
if ($Inspect) {
    function Test-Profile($commandLine) {
        $match = [regex]::Match($commandLine, '(?:^|\s)(?:"--user-data-dir=([^"]+)"|--user-data-dir="([^"]+)"|--user-data-dir=(\S+))')
        if (-not $match.Success) { return $false }
        $value = $match.Groups[1].Value
        if (-not $value) { $value = $match.Groups[2].Value }
        if (-not $value) { $value = $match.Groups[3].Value }
        return [string]::Equals(
            [IO.Path]::GetFullPath($value).TrimEnd('\'),
            [IO.Path]::GetFullPath($ProfileDir).TrimEnd('\'),
            [StringComparison]::OrdinalIgnoreCase
        )
    }
    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)
    if ($listeners.Count) {
        foreach ($listener in $listeners) {
            $owner = Get-CimInstance Win32_Process -Filter "ProcessId = $($listener.OwningProcess)"
            if ($owner.Name -ine 'chrome.exe' -or -not (Test-Profile $owner.CommandLine)) {
                @{ status = 'conflict'; reason = "Windows port $Port is occupied by another process or Chrome profile." } | ConvertTo-Json -Compress
                exit 0
            }
        }
        @{ status = 'ready' } | ConvertTo-Json -Compress
    } else {
        # Only inspect Chrome command lines; never close unrelated browsers.
        $sameProfile = @(Get-CimInstance Win32_Process -Filter "Name = 'chrome.exe'" |
            Where-Object { $_.CommandLine -and (Test-Profile $_.CommandLine) })
        if ($sameProfile.Count) {
            @{ status = 'profile_busy'; reason = 'This GEOVis profile is already open on another port or without debugging. Close only its windows, then try Connect again.' } | ConvertTo-Json -Compress
        } else {
            @{ status = 'free' } | ConvertTo-Json -Compress
        }
    }
    exit 0
}

# Console stdin can block inside CopyToAsync before it returns its task on
# Windows PowerShell. Use a dedicated .NET thread so downloads always start.
Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Net.Sockets;
using System.Threading;
public static class GeoVisPipe {
    public static void Run(TcpClient client) {
        var stream = client.GetStream();
        var input = Console.OpenStandardInput();
        var output = Console.OpenStandardOutput();
        var upload = new Thread(() => {
            try {
                input.CopyTo(stream);
                client.Client.Shutdown(SocketShutdown.Send);
            } catch (Exception) { }
        });
        upload.IsBackground = true;
        upload.Start();
        stream.CopyTo(output);
        output.Flush();
    }
}
'@
$client = New-Object System.Net.Sockets.TcpClient
try {
    $connection = $client.ConnectAsync('127.0.0.1', $Port)
    if (-not $connection.Wait(3000)) { throw 'Chrome connection timed out.' }
    [GeoVisPipe]::Run($client)
}
finally {
    $client.Close()
}
