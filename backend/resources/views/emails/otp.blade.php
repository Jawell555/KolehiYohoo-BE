<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #f8fafc;
            padding: 20px;
        }

        .card {
            background: #ffffff;
            max-width: 480px;
            margin: 0 auto;
            border-radius: 12px;
            padding: 32px;
            border: 1px solid #e2e8f0;
            text-align: center;
        }

        .logo {
            font-size: 24px;
            font-weight: 700;
            color: #4f46e5;
            margin-bottom: 24px;
        }

        .otp-code {
            font-size: 36px;
            font-weight: 800;
            letter-spacing: 8px;
            color: #1e293b;
            background: #f1f5f9;
            padding: 16px 24px;
            border-radius: 8px;
            margin: 24px 0;
            display: inline-block;
        }

        .footer {
            font-size: 13px;
            color: #64748b;
            margin-top: 24px;
        }
    </style>
</head>

<body>
    <div class="card">
        <div class="logo">🎓 KolehiYohoo</div>
        <h2>Verify Email Address</h2>
        <p>KolehiYohoo {{ $name }}!</p>
        <p>Use the 6-digit code below to complete your registration. This code expires in 10 minutes:</p>

        <div class="otp-code">{{ $otp }}</div>

        <p>Answering this feedback form after use will help our team create a more suitable website for your needs.</p>
        <a href="{{ config('mail.feedback.url') }}">Answer Feedback Form</a>
        <p>If you have any inquiries, please contact our team at <a
                href="mailto:{{ config('mail.support.address') }}">{{ config('mail.support.address') }}</a></p>
        <p class="footer">If you didn't create a KolehiYohoo account, you can safely ignore this email.</p>
    </div>
</body>

</html>
