<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;
$assets = PublicPages::assets();
$filter = $_GET['modalidade'] ?? '';
if (!in_array($filter, ['oficial', 'appai'], true)) $filter = '';
$availability = static fn(array $entry): string => $entry['status'] === 'open' ? 'available' : 'closed';
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title><?= esc_html($title) ?> | Re Almeida Kits</title>
    <meta name="description" content="<?= esc_attr($description) ?>">
    <?php if (!$indexable): ?><meta name="robots" content="noindex,nofollow"><?php endif; ?>
    <?php if ($canonical): ?>
        <link rel="canonical" href="<?= esc_url($canonical) ?>">
        <meta property="og:type" content="website">
        <meta property="og:title" content="<?= esc_attr($title) ?>">
        <meta property="og:description" content="<?= esc_attr($description) ?>">
        <meta property="og:url" content="<?= esc_url($canonical) ?>">
        <meta property="og:image" content="<?= esc_url($image) ?>">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="<?= esc_attr($title) ?>">
        <meta name="twitter:description" content="<?= esc_attr($description) ?>">
        <meta name="twitter:image" content="<?= esc_url($image) ?>">
    <?php endif; ?>
    <?php if ($race && $indexable): ?>
        <script type="application/ld+json"><?= wp_json_encode([
            '@context' => 'https://schema.org', '@type' => 'WebPage',
            'name' => $title, 'description' => $description, 'url' => $canonical,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <?php endif; ?>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="stylesheet" href="/design/tokens.css">
    <link rel="stylesheet" href="/design/chrome.css">
    <?php foreach ($assets['css'] ?? [] as $css): ?><link rel="stylesheet" href="<?= esc_url('/' . $css) ?>"><?php endforeach; ?>
    <?php if (!empty($assets['file'])): ?><script type="module" src="<?= esc_url('/' . $assets['file']) ?>"></script><?php endif; ?>
    <script defer src="/design/whatsapp.js"></script>
</head>
<body>
<div id="public-header">
    <a class="skip" href="#conteudo">Pular para o conteúdo</a>
    <header class="header rak-chrome rak-site-header">
        <nav class="container header-inner rak-fallback-nav" aria-label="Navegação principal">
            <a href="/"><img class="brand" src="/brand/logo-corredor-original.jpg" width="180" height="65" alt="Re Almeida Kits, início"></a>
            <a href="/">Início</a>
            <a href="/corridas" aria-current="location">Solicitar kit</a>
            <a href="/acompanhamento">Meus pedidos</a>
            <a href="/conta">Minha conta</a>
        </nav>
    </header>
</div>
<main id="conteudo" tabindex="-1" class="flow-shell">
    <div class="container page">
        <?php if (!$found): ?>
            <h1>Corrida não encontrada</h1>
            <p><a href="/corridas">Ver corridas publicadas</a></p>
        <?php elseif ($race): ?>
            <?php $entry = $race; require __DIR__ . '/PublicRaceDetail.php'; ?>
        <?php else: ?>
            <div class="page-title race-filter-title">
                <span class="eyebrow">PARA VOCÊ OU MAIS PESSOAS</span>
                <h1>Escolha suas corridas</h1>
                <p>Selecione uma ou várias corridas e configure as opções de cada participante.</p>
            </div>
            <form action="/corridas" method="get" id="public-race-filter" class="race-filter" role="group" aria-label="Modalidades da corrida">
                <?php foreach (['' => 'Todas', 'oficial' => 'Kit Oficial', 'appai' => 'Kit APPAI'] as $id => $label): ?>
                    <button class="modality-choice" type="submit" name="modalidade" value="<?= esc_attr($id) ?>" aria-pressed="<?= $filter === $id ? 'true' : 'false' ?>">
                        <span><?= esc_html($label) ?></span>
                        <span class="modality-choice-status" aria-hidden="true"><span class="modality-choice-check">✓</span> Selecionado</span>
                    </button>
                <?php endforeach; ?>
            </form>
            <?php $matches = !$filter ? $catalog : array_filter($catalog, static fn($entry) => in_array($filter, array_column($entry['modalities'] ?? [], 'id'), true)); ?>
            <p role="status" id="public-race-empty" <?= $matches ? 'hidden' : '' ?>><?= $catalog ? 'Nenhuma corrida para a modalidade selecionada.' : 'Nenhuma corrida publicada no momento.' ?></p>
            <div class="grid three">
                <?php foreach ($catalog as $key => $entry): ?>
                    <article class="event-card" data-race-modalities="<?= esc_attr(implode(' ', array_column($entry['modalities'] ?? [], 'id'))) ?>" <?= $filter && !isset($matches[$key]) ? 'hidden' : '' ?>>
                        <div class="event-image">
                            <?php if (!empty($entry['image'])): ?>
                                <?php PublicPages::image($entry['image'], '', true); ?>
                            <?php else: ?>
                                <div class="event-image-missing">Imagem ainda não cadastrada</div>
                            <?php endif; ?>
                        </div>
                        <div class="card-body">
                            <h2><a class="event-card-link" href="<?= esc_url('/corridas/' . $entry['slug']) ?>"><?= esc_html($entry['name']) ?></a></h2>
                            <span class="availability <?= $availability($entry) ?>"><?= esc_html(PublicPages::availability($entry)) ?></span>
                            <p class="icon-line"><?= esc_html(PublicPages::date($entry['raceDate'] ?? '', 'd/m/Y') ?: 'Data a confirmar') ?><?= empty($entry['raceTime']) ? '' : esc_html(' · ' . $entry['raceTime']) ?></p>
                            <p class="icon-line"><?= esc_html(($entry['location'] ?? '') ?: 'Local a confirmar') ?></p>
                            <div class="card-selection">
                                <div data-race-selection="<?= esc_attr($entry['id']) ?>"></div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($found): ?><div id="public-selection"></div><?php endif; ?>
    </div>
</main>
<div id="public-footer">
    <footer class="footer"><div class="container">
        <p>Re Almeida Kits · Serviço de retirada de kits de corrida.</p>
        <a href="/orientacoes">Orientações</a> · <a href="/privacidade">Privacidade</a>
    </div></footer>
</div>
<div id="public-races"></div>
</body>
</html>
