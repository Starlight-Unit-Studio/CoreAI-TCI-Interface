<?php
declare(strict_types=1);

function coreui_privacy_notice_language(mixed $value): string {
  return $value === 'en' ? 'en' : 'de';
}

function coreui_legal_notice_render(string $kind,string $lang,string $notice): string {
  $imprint=$kind==='imprint';
  $lang = coreui_privacy_notice_language($lang);
  $de = $lang === 'de';
  $title = $imprint ? ($de ? 'Impressum' : 'Legal notice') : ($de ? 'Datenschutzerkl&auml;rung' : 'Privacy notice');
  $heading = $imprint ? ($de ? 'Betreiberangaben dieser Installation' : 'Operator details for this installation') : ($de ? 'Datenschutz dieser Installation' : 'Privacy of this installation');
  $missing = $de
    ? 'Der Betreiber hat noch keine Datenschutzerkl&auml;rung in dieser Sprache bereitgestellt. Frage den Betreiber nach den vollst&auml;ndigen Informationen, bevor du personenbezogene Daten eingibst.'
    : 'The operator has not provided a privacy notice in this language. Ask the operator for complete information before entering personal data.';
  if($imprint) $missing=$de ? 'Der Betreiber hat noch kein Impressum in dieser Sprache bereitgestellt.' : 'The operator has not provided a legal notice in this language.';
  $intro = $de
    ? 'CoreAI ist selbst hostbare Software. Der Anbieter der Software ist nicht automatisch der datenschutzrechtlich Verantwortliche dieser Installation. Die konkrete Verarbeitung richtet sich nach der Konfiguration und den genutzten Funktionen.'
    : 'CoreAI is self-hostable software. The software provider is not automatically the controller of this installation. Actual processing depends on its configuration and the features used.';
  $technical = $de
    ? 'Je nach Nutzung verarbeitet CoreAI Konto- und Sicherheitsdaten, Chats, Erinnerungen, Projekte, Dateien, Medien, Nutzungsdaten und Browser-Sitzungen. Lokale Modelle und optionale externe Modelle, Suchdienste, Zielwebseiten, Passwortmanager sowie E-Mail- und Push-Dienste sind getrennte Datenwege. Bei externen Diensten k&ouml;nnen Daten den eigenen Server verlassen.'
    : 'Depending on use, CoreAI processes account and security data, chats, memory, projects, files, media, usage data and browser sessions. Local models and optional external models, search services, destination websites, password managers, mail and push services are separate data paths. External services may receive data outside the installation.';
  $label = $de ? 'Technische Produktinformation' : 'Technical product information';
  $safeNotice = htmlspecialchars(trim($notice), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  $content = $safeNotice === '' ? '<p role="status">' . $missing . '</p>' : '<div class="notice">' . $safeNotice . '</div>';
  $documentQuery=$imprint ? 'document=imprint&amp;' : '';
  $extra=$imprint ? '<p>'.($de ? 'Diese Angaben stammen vom Betreiber dieser Installation. Der Softwareanbieter ist nicht automatisch deren Betreiber.' : 'These details are supplied by the operator of this installation. The software provider is not automatically its operator.').'</p>'
    : '<h2>'.$label.'</h2><p>'.$intro.'</p><p>'.$technical.'</p>';
  return '<!doctype html><html lang="' . $lang . '"><head><meta charset="utf-8">'
    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<meta name="robots" content="noindex,nofollow"><title>' . $title . ' | CoreAI</title>'
    . '<style>html{color-scheme:light dark}body{font:1rem/1.6 system-ui,sans-serif;max-width:48rem;margin:auto;padding:1.25rem;overflow-wrap:anywhere}nav{display:flex;flex-wrap:wrap;gap:1rem}a:focus-visible{outline:2px solid currentColor}.notice{white-space:pre-wrap}h1,h2{line-height:1.25}</style></head><body>'
    . '<nav aria-label="Language"><a href="?' . $documentQuery . 'lang=de" lang="de">Deutsch</a><a href="?' . $documentQuery . 'lang=en" lang="en">English</a></nav>'
    . '<main><h1>' . $title . '</h1><h2>' . $heading . '</h2>' . $content
    . $extra . '</main>'
    . '</body></html>';
}


function coreui_privacy_notice_render(string $lang,string $notice): string {
  return coreui_legal_notice_render('privacy',$lang,$notice);
}
function coreui_imprint_notice_render(string $lang,string $notice): string {
  return coreui_legal_notice_render('imprint',$lang,$notice);
}
