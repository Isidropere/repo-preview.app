<?php

namespace App\Mail;

use App\Models\PagoCompra;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class FacturaFiscalMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public PagoCompra $compra,
        public string $pdfBinary,
        public ?string $notaCorreo = null,
    ) {}

    public function envelope(): Envelope
    {
        $referencia = $this->compra->ncf
            ? "e-NCF {$this->compra->ncf}"
            : "Orden #" . Str::limit($this->compra->id_pago_compra, 8, '');

        $tipoTitulo = ($this->compra->tipo_comprobante ?? 'E32') === 'E31'
            ? 'Factura de Crédito Fiscal (E31)'
            : 'Factura Fiscal de Consumo (E32)';

        return new Envelope(
            subject: "{$tipoTitulo} — {$referencia} | Cámbialo RD",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.factura_fiscal',
            with: [
                'compra'     => $this->compra,
                'notaCorreo' => $this->notaCorreo,
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $sufijo = $this->compra->ncf ?: Str::limit($this->compra->id_pago_compra, 8, '');

        return [
            Attachment::fromData(fn () => $this->pdfBinary, "factura-fiscal-{$sufijo}.pdf")
                ->withMime('application/pdf'),
        ];
    }
}
