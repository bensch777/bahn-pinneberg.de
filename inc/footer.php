<?php
/**
 * Gemeinsamer Footer fuer Startseite, FAQ und Changelog. Erwartet $root (Pfad zum
 * Wurzelverzeichnis, "./" oder "../") und $current ("lage", "faq", "news", "eilmeldungen", "stoerungen", "karte", "statistik", "changelog", "impressum", "mcp-hilfe", "nutzungsbedingungen", "einstellungen" oder "ereignis").
 */
?>
<footer class="site-foot">
	<div class="wrap site-foot__grid">
		<div class="site-foot__about">
			<a class="site-foot__brand" href="<?= $root ?>">Bahn-Pinneberg.de</a>
			<p><span class="site-foot__lang">St&ouml;rungen, Abfahrten und Eilmeldungen der RB60, RB61 und RB71 zwischen Hamburg, Elmshorn, Itzehoe und Wrist. </span>Ein privates Projekt, keine offizielle Seite von Nordbahn/DB.</p>
<?php
$recht = [];
if ($current !== 'impressum') { $recht[] = '<a href="' . $root . 'impressum/" rel="nofollow">Impressum &amp; Datenschutz</a>'; }
if ($current !== 'nutzungsbedingungen') { $recht[] = '<a href="' . $root . 'nutzungsbedingungen/" rel="nofollow">Nutzungsbedingungen</a>'; }
if ($recht): ?>
			<p class="site-foot__recht"><?= implode(' &middot; ', $recht) ?></p>
<?php endif; ?>
		</div>
		<div class="site-foot__seite">
			<h2 class="site-foot__head">Seite</h2>
			<ul class="site-foot__list">
<?php if (nordbahn_feedback_webhook() !== ''): ?>
				<?= nb_render_feedback_link() ?>

<?php endif; ?>
<?php if ($current !== 'faq'): ?>
				<li><a href="<?= $root ?>faq/">H&auml;ufige Fragen</a></li>
<?php endif; ?>
<?php if ($current !== 'changelog'): ?>
				<li><a href="<?= $root ?>changelog/">Was ist neu</a></li>
<?php endif; ?>
<?php if ($current !== 'mcp-hilfe'): ?>
				<li><a href="<?= $root ?>mcp-hilfe/">In Claude und ChatGPT</a></li>
<?php endif; ?>
<?php if ($current !== 'nutzungsbedingungen'): ?>
				<li class="site-foot__recht-eintrag"><a href="<?= $root ?>nutzungsbedingungen/" rel="nofollow">Nutzungsbedingungen</a></li>
<?php endif; ?>
<?php if ($current !== 'impressum'): ?>
				<li class="site-foot__recht-eintrag"><a href="<?= $root ?>impressum/" rel="nofollow">Impressum &amp; Datenschutz</a></li>
<?php endif; ?>
			</ul>
		</div>
	</div>
</footer>
<?php if (nordbahn_feedback_webhook() !== ''): ?>
<?= nb_render_feedback($root) ?>

<?php endif; ?>
