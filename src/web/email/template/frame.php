<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

function email_frame(string $title, string $innerHtml): string
{
    $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$safeTitle}</title>
<style>
  body { margin: 0; padding: 24px; background: #f6f3f1; color: #1c1c1c; font-family: "Segoe UI", "PingFang HK", "Microsoft JhengHei", sans-serif; font-size: 16px; line-height: 1.5; }
  .card { max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e4ddd8; border-radius: 12px; padding: 28px 32px; }
  h1 { font-size: 22px; line-height: 1.3; margin: 0 0 20px; font-weight: 650; }
  h2 { font-size: 16px; line-height: 1.3; margin: 20px 0 8px; font-weight: 650; }
  p { margin: 0 0 12px; }
  ul { margin: 0 0 12px; padding-left: 20px; }
  li { margin: 0 0 4px; }
  .label { color: #5c534c; }
  a { color: #8f3d47; }
  .note { margin-top: 20px; }
</style>
</head>
<body>
  <div class="card">
    <h1>{$safeTitle}</h1>
    {$innerHtml}
  </div>
</body>
</html>
HTML;
}
