<?php
// public/admin/pagos.php
declare(strict_types=1);

define('FRANWIL_ADMIN_BOOTSTRAP', true);
require __DIR__ . '/_layout.php';

$methodLabels = [
    'cash'       => 'Efectivo',
    'transfer'   => 'Transferencia',
    'pago_movil' => 'Pago Móvil',
    'card'       => 'Tarjeta / Punto',
    'other'      => 'Otro',
];

$pendingPayments = $pdo->query(
    "SELECT pay.id, pay.amount_usd, pay.method, pay.reference, pay.proof_path, pay.paid_at,
            s.id AS subscription_id,
            c.full_name, c.document_id, c.phone,
            p.name AS plan_name, p.billing_days
       FROM payments pay
       JOIN subscriptions s ON s.id = pay.subscription_id
       JOIN customers c ON c.id = s.customer_id
       JOIN plans p ON p.id = s.plan_id
      WHERE pay.status = 'pending'
      ORDER BY pay.paid_at ASC, pay.id ASC"
)->fetchAll();

$storeWhatsapp = (string) ($config['store']['whatsapp'] ?? '');

$renderAdminHeader('Pagos pendientes', 'pagos');
?>
<div class="mb-6 flex flex-col sm:flex-row sm:items-end sm:justify-between gap-2">
    <div>
        <h1 class="text-2xl font-extrabold text-navy-950">Cola de pagos pendientes</h1>
        <p class="text-sm text-slate-600 mt-0.5">Verifica el comprobante y aprueba o rechaza en un clic.</p>
    </div>
    <span class="text-xs font-bold text-slate-500">
        Pendientes: <strong id="pending-counter" class="text-navy-950"><?= count($pendingPayments) ?></strong>
    </span>
</div>

<div id="feedback-banner" role="alert" class="hidden mb-5 rounded-xl border px-4 py-3 text-sm font-medium"></div>

<?php if ($pendingPayments === []): ?>
    <section class="rounded-2xl bg-white border border-slate-200 p-10 text-center shadow-sm">
        <p class="text-lg font-extrabold text-navy-950">Todo al día</p>
        <p class="text-sm text-slate-500 mt-1">No hay pagos pendientes por verificar en este momento.</p>
    </section>
<?php else: ?>
    <div id="payments-list" class="grid gap-4 md:grid-cols-2">
        <?php foreach ($pendingPayments as $pay): ?>
            <?php
                $paymentId = (int) $pay['id'];
                $billingDays = (int) $pay['billing_days'];
                $proofPath = (string) ($pay['proof_path'] ?? '');
                $proofExt = $proofPath !== '' ? strtolower(pathinfo($proofPath, PATHINFO_EXTENSION)) : '';
                $proofUrl = '../api/view_proof.php?payment_id=' . $paymentId;
                $methodLabel = $methodLabels[(string) $pay['method']] ?? (string) $pay['method'];
                $customerPhoneDigits = preg_replace('/\D+/', '', (string) ($pay['phone'] ?? '')) ?? '';
                if (str_starts_with($customerPhoneDigits, '0') && strlen($customerPhoneDigits) === 11) {
                    $customerPhoneDigits = '58' . substr($customerPhoneDigits, 1);
                }
            ?>
            <article data-payment-card="<?= $paymentId ?>" class="rounded-2xl bg-white border border-slate-200 shadow-sm p-5 flex flex-col justify-between gap-4">
                <div class="space-y-3">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <span class="inline-block rounded-full bg-gold-100 text-navy-950 text-[11px] font-extrabold px-2.5 py-0.5">
                                Pago #<?= $paymentId ?> &bull; <?= $esc($methodLabel) ?>
                            </span>
                            <h2 class="text-lg font-extrabold text-navy-950 truncate mt-1.5"><?= $esc((string) $pay['full_name']) ?></h2>
                            <p class="text-xs text-slate-500">
                                <?= $esc((string) $pay['document_id']) ?> &bull; <?= $esc((string) ($pay['phone'] ?? 'Sin teléfono')) ?>
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <span class="block text-2xl font-extrabold text-navy-950">$<?= number_format((float) $pay['amount_usd'], 2) ?></span>
                            <span class="block text-[11px] font-semibold text-slate-500"><?= $esc((string) $pay['plan_name']) ?></span>
                        </div>
                    </div>

                    <dl class="rounded-xl bg-slate-50 border border-slate-200 p-3 text-xs space-y-1.5">
                        <div class="flex justify-between gap-2">
                            <dt class="text-slate-500 font-medium">Referencia</dt>
                            <dd class="font-extrabold text-navy-950"><?= $esc((string) ($pay['reference'] ?? 'No aplica (efectivo)')) ?></dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-slate-500 font-medium">Recibido</dt>
                            <dd class="font-semibold text-slate-700"><?= $esc((new DateTimeImmutable((string) $pay['paid_at']))->format('d/m/Y h:i a')) ?></dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-slate-500 font-medium">Suscripción</dt>
                            <dd class="font-semibold text-slate-700">#<?= (int) $pay['subscription_id'] ?></dd>
                        </div>
                    </dl>

                    <?php if ($proofPath !== ''): ?>
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-2.5">
                            <?php if ($proofExt === 'pdf'): ?>
                                <button type="button" data-preview-url="<?= $esc($proofUrl) ?>" data-preview-type="pdf"
                                        class="w-full rounded-lg bg-white border border-slate-300 hover:border-navy-900 py-2.5 text-xs font-bold text-navy-900 transition">
                                    Ver comprobante PDF
                                </button>
                            <?php else: ?>
                                <button type="button" data-preview-url="<?= $esc($proofUrl) ?>" data-preview-type="image"
                                        class="w-full block overflow-hidden rounded-lg group">
                                    <img src="<?= $esc($proofUrl) ?>" alt="Comprobante del pago #<?= $paymentId ?>"
                                         class="w-full max-h-44 object-cover group-hover:scale-[1.02] transition">
                                    <span class="block text-center text-[11px] font-bold text-navy-900 pt-1.5">Tocar para ampliar comprobante</span>
                                </button>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <p class="text-xs italic text-slate-400">Sin archivo de comprobante adjunto.</p>
                    <?php endif; ?>

                    <div>
                        <label for="note-<?= $paymentId ?>" class="sr-only">Nota de revisión</label>
                        <input id="note-<?= $paymentId ?>" type="text" maxlength="255" placeholder="Nota opcional (ej: motivo si rechazas)"
                               class="w-full rounded-xl border border-slate-300 px-3 py-2 text-xs focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-1">
                    <button type="button"
                            data-action="approve"
                            data-payment-id="<?= $paymentId ?>"
                            data-customer-name="<?= $esc((string) $pay['full_name']) ?>"
                            data-customer-phone="<?= $esc($customerPhoneDigits) ?>"
                            data-plan-name="<?= $esc((string) $pay['plan_name']) ?>"
                            class="rounded-xl bg-emerald-600 hover:bg-emerald-500 disabled:opacity-60 text-white font-extrabold text-xs px-3 py-3 transition min-h-[46px]">
                        Aprobar y Activar (+<?= $billingDays ?> días)
                    </button>
                    <button type="button"
                            data-action="reject"
                            data-payment-id="<?= $paymentId ?>"
                            class="rounded-xl bg-red-50 hover:bg-red-100 border border-red-200 disabled:opacity-60 text-red-700 font-extrabold text-xs px-3 py-3 transition min-h-[46px]">
                        Rechazar
                    </button>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<div id="proof-modal" role="dialog" aria-modal="true" class="hidden fixed inset-0 z-50 bg-navy-950/85 p-4 flex items-center justify-center">
    <div class="relative w-full max-w-2xl bg-white rounded-2xl overflow-hidden shadow-2xl">
        <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between">
            <h3 class="text-sm font-extrabold text-navy-950">Vista previa del comprobante</h3>
            <button type="button" id="close-proof-modal" class="rounded-lg px-2.5 py-1 text-xs font-bold text-slate-600 hover:bg-slate-100">Cerrar</button>
        </div>
        <div id="proof-modal-body" class="p-3 bg-slate-100 max-h-[80vh] overflow-auto flex items-center justify-center"></div>
    </div>
</div>

<script>
    const feedback = document.getElementById('feedback-banner');
    const pendingCounter = document.getElementById('pending-counter');
    const modal = document.getElementById('proof-modal');
    const modalBody = document.getElementById('proof-modal-body');

    const showFeedback = (tone, message, waUrl = null) => {
        feedback.replaceChildren();
        feedback.className = tone === 'ok'
            ? 'mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900 flex flex-wrap items-center justify-between gap-2'
            : 'mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-800';

        const text = document.createElement('span');
        text.textContent = message;
        feedback.appendChild(text);

        if (waUrl) {
            const link = document.createElement('a');
            link.href = waUrl;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.className = 'rounded-lg bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-bold px-3 py-1.5 transition';
            link.textContent = 'Avisar al cliente por WhatsApp';
            feedback.appendChild(link);
        }
    };

    const openProof = (url, type) => {
        modalBody.replaceChildren();
        if (type === 'pdf') {
            const frame = document.createElement('iframe');
            frame.src = url;
            frame.className = 'w-full h-[70vh] rounded-lg bg-white';
            modalBody.appendChild(frame);
        } else {
            const img = document.createElement('img');
            img.src = url;
            img.alt = 'Comprobante ampliado';
            img.className = 'max-w-full max-h-[75vh] rounded-lg shadow';
            modalBody.appendChild(img);
        }
        modal.classList.remove('hidden');
    };

    document.querySelectorAll('[data-preview-url]').forEach((btn) => {
        btn.addEventListener('click', () => openProof(btn.dataset.previewUrl, btn.dataset.previewType));
    });

    document.getElementById('close-proof-modal').addEventListener('click', () => modal.classList.add('hidden'));
    modal.addEventListener('click', (event) => {
        if (event.target === modal) modal.classList.add('hidden');
    });

    document.querySelectorAll('[data-action]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const paymentId = Number(btn.dataset.paymentId);
            const decision = btn.dataset.action;
            const noteInput = document.getElementById(`note-${paymentId}`);
            const note = noteInput ? noteInput.value.trim() : '';
            const card = document.querySelector(`[data-payment-card="${paymentId}"]`);

            if (decision === 'reject' && !window.confirm(`¿Confirmas rechazar el pago #${paymentId}?`)) {
                return;
            }

            card.querySelectorAll('button').forEach((b) => { b.disabled = true; });

            try {
                const response = await fetch('../api/verify_payment.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                    body: JSON.stringify({ payment_id: paymentId, decision, note }),
                });
                const json = await response.json().catch(() => null);

                if (!response.ok || !json?.ok) {
                    showFeedback('error', json?.error?.message || 'No se pudo procesar el pago.');
                    card.querySelectorAll('button').forEach((b) => { b.disabled = false; });
                    return;
                }

                card.remove();
                const remaining = Math.max(0, Number(pendingCounter.textContent) - 1);
                pendingCounter.textContent = String(remaining);

                const waSent = json.data.whatsapp_notification?.sent === true;

                if (decision === 'approve') {
                    const phone = btn.dataset.customerPhone || '';
                    const passLink = json.data.pass_url || new URL('../mi-pase.php', window.location.href).href;
                    const msg = `Hola ${btn.dataset.customerName}, tu ${btn.dataset.planName} en Franwil Ferretería y + ya fue ACTIVADO hasta ${json.data.current_period_end}. Consulta tu QR aquí: ${passLink}`;
                    const waUrl = (!waSent && phone) ? `https://wa.me/${phone}?text=${encodeURIComponent(msg)}` : null;
                    const statusText = waSent
                        ? `Pago #${paymentId} aprobado. WhatsApp automático enviado por WAHA.`
                        : `Pago #${paymentId} aprobado y suscripción activada.`;
                    showFeedback('ok', statusText, waUrl);
                } else {
                    const statusText = waSent
                        ? `Pago #${paymentId} rechazado. Aviso enviado por WAHA.`
                        : `Pago #${paymentId} rechazado correctamente.`;
                    showFeedback('ok', statusText);
                }
            } catch {
                showFeedback('error', 'Error de conexión al comunicarse con el servidor.');
                card.querySelectorAll('button').forEach((b) => { b.disabled = false; });
            }
        });
    });
</script>
<?php
$renderAdminFooter();
