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

        .btn {
            display: inline-block;
            background-color: #4f46e5;
            color: #ffffff !important;
            padding: 12px 28px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            margin: 24px 0;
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
        <h2>Reset Your Password</h2>
        <p>Hello {{ $name }}!</p>
        <p>We received a request to reset your password. Click the button below to choose a new password. This link will
            expire in 60 minutes:</p>

        <a href="{{ $resetUrl }}" class="btn">Reset Password</a>

        <p class="footer">If you did not request a password reset, you can safely ignore this email.</p>
    </div>
</body>

</html>
