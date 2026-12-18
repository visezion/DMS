# Generates src\Dms.Desktop\app.ico (a simple shield). Nothing is downloaded. Re-run only to change the design.
$ErrorActionPreference = "Stop"
Add-Type -AssemblyName System.Drawing

$out = Join-Path $PSScriptRoot "src\Dms.Desktop\app.ico"
$sizes = 16, 24, 32, 48, 64, 128, 256

function New-ShieldPng([int]$size) {
  $bmp = New-Object System.Drawing.Bitmap $size, $size, ([System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
  $g = [System.Drawing.Graphics]::FromImage($bmp)
  $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
  $g.Clear([System.Drawing.Color]::Transparent)

  $s = [double]$size
  $path = New-Object System.Drawing.Drawing2D.GraphicsPath
  $left = $s * 0.14; $right = $s * 0.86; $top = $s * 0.06; $mid = $s * 0.52; $bottom = $s * 0.95; $cx = $s * 0.5
  $pts = @(
    (New-Object System.Drawing.PointF $cx, $top),
    (New-Object System.Drawing.PointF $right, ($s * 0.20)),
    (New-Object System.Drawing.PointF $right, $mid)
  )
  $path.AddLine($pts[0], $pts[1])
  $path.AddLine($pts[1], $pts[2])
  $path.AddBezier($right, $mid, $right, ($s * 0.78), $cx, $bottom, $cx, $bottom)
  $path.AddBezier($cx, $bottom, $left, ($s * 0.78), $left, $mid, $left, $mid)
  $path.AddLine($left, $mid, $left, ($s * 0.20))
  $path.CloseFigure()

  $rect = New-Object System.Drawing.RectangleF 0, 0, $s, $s
  $brush = New-Object System.Drawing.Drawing2D.LinearGradientBrush $rect, ([System.Drawing.Color]::FromArgb(255, 59, 130, 246)), ([System.Drawing.Color]::FromArgb(255, 29, 78, 216)), 90.0
  $g.FillPath($brush, $path)
  $pen = New-Object System.Drawing.Pen ([System.Drawing.Color]::FromArgb(255, 30, 58, 138)), ([single][Math]::Max(1.0, $s / 40.0))
  $g.DrawPath($pen, $path)

  # A white check mark inside the shield.
  $w = [single][Math]::Max(1.5, $s / 11.0)
  $cp = New-Object System.Drawing.Pen ([System.Drawing.Color]::White), $w
  $cp.StartCap = [System.Drawing.Drawing2D.LineCap]::Round
  $cp.EndCap = [System.Drawing.Drawing2D.LineCap]::Round
  $cp.LineJoin = [System.Drawing.Drawing2D.LineJoin]::Round
  $g.DrawLines($cp, [System.Drawing.PointF[]]@(
    (New-Object System.Drawing.PointF ($s * 0.32), ($s * 0.50)),
    (New-Object System.Drawing.PointF ($s * 0.45), ($s * 0.63)),
    (New-Object System.Drawing.PointF ($s * 0.69), ($s * 0.36))
  ))
  $g.Dispose()

  $ms = New-Object System.IO.MemoryStream
  $bmp.Save($ms, [System.Drawing.Imaging.ImageFormat]::Png)
  $bmp.Dispose()
  return , $ms.ToArray()
}

$images = foreach ($size in $sizes) { , (New-ShieldPng $size) }

$fs = [System.IO.File]::Create($out)
$bw = New-Object System.IO.BinaryWriter $fs
$bw.Write([uint16]0); $bw.Write([uint16]1); $bw.Write([uint16]$sizes.Count)
$offset = 6 + 16 * $sizes.Count
for ($i = 0; $i -lt $sizes.Count; $i++) {
  $size = $sizes[$i]
  $dim = if ($size -ge 256) { 0 } else { $size }
  $bw.Write([byte]$dim); $bw.Write([byte]$dim); $bw.Write([byte]0); $bw.Write([byte]0)
  $bw.Write([uint16]1); $bw.Write([uint16]32)
  $bw.Write([uint32]$images[$i].Length); $bw.Write([uint32]$offset)
  $offset += $images[$i].Length
}
foreach ($img in $images) { $bw.Write($img) }
$bw.Close(); $fs.Close()
Write-Host "Wrote $out"
