<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KolehiYohoo! - Programs Added</title>
</head>

<body style="font-family: Arial, sans-serif; font-size: 15px; line-height: 1.6; color: #333333; margin: 0; padding: 20px;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff;">
        <p style="margin: 0 0 16px 0; font-size: 17px;"><strong>KolehiYOHOO! {{ $recipientName }}!</strong></p>

        <p style="margin: 0 0 16px 0;">
            The following programs have been added to the catalog and linked to
            <strong>{{ $universityName }}</strong>:
        </p>

        <ul style="margin: 0 0 24px 0; padding-left: 24px;">
            @foreach ($programNames as $programName)
                <li>{{ $programName }}</li>
            @endforeach
        </ul>

        <p style="margin: 0; color: #555555;">Best regards,<br><strong>KolehiYohoo Admin Team</strong></p>
    </div>
</body>

</html>
