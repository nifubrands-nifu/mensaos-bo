<?php

namespace App\Mail;

use App\Models\PayrollRun;
use App\Models\Payslip;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** One employee's payslip, in the body of the message. Contains pay details: send only to the employee's own address. */
class PayslipMail extends Mailable
{
    public function __construct(public readonly Payslip $payslip, public readonly PayrollRun $run) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your payslip for '.$this->run->period_start->format('F Y'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.payslip', with: ['s' => $this->payslip, 'run' => $this->run]);
    }
}
