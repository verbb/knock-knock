# Automation Key

The automation key lets tools reach a protected site without the login page. End-to-end tests, uptime monitors, visual regression tools, link checkers and screenshot services can't type a password, so they send a secret in a request header instead.

## Creating a Key

Go to **Knock Knock → Settings → Exceptions** and click **Generate a key** under **Automation Key**, then save. **Copy** copies the key, and the settings show a sample request that uses it.

Keep the key out of project config by using an environment variable. Generate the key, copy it into your `.env` file, then replace the value in the field with the variable's name, such as `$KNOCK_KNOCK_AUTOMATION_KEY`. You can also set it with the [`automationKey`](../get-started/configuration.md#automationkey) setting.

## Sending the Key

Tools send the key in an `X-Knock-Knock-Key` header with each request. For example, to check a protected page from the command line:

```shell
curl -H "X-Knock-Knock-Key: your-key" https://staging.example.com/about
```

In a Playwright test, add the header to every request the browser makes, in `playwright.config.ts`:

```ts
import { defineConfig } from '@playwright/test';

export default defineConfig({
    use: {
        baseURL: 'https://staging.example.com',
        extraHTTPHeaders: {
            'X-Knock-Knock-Key': process.env.KNOCK_KNOCK_AUTOMATION_KEY ?? '',
        },
    },
});
```

Requests with the key see protected pages as a visitor with access would. Their responses get no-cache and `noindex` headers, so a shared cache never stores them for other visitors.

The key only works as a header. Entering it on the login page does nothing, so it can't be shared like a password.

## Limiting Where It's Accepted

The key works from any address by default, including addresses in **Deny IPs** and visitors outside Allow IPs when the [IP mode](ip-rules.md#choosing-an-ip-mode) shows them a 404. To accept it only from your CI runners or monitoring service, list their addresses or ranges under **Limit to IPs**.

## Revoking a Key

Click **Remove** and save to stop accepting the key, or generate a new one to replace it. Any tool still sending the old key gets the login page, or a `401` for JSON requests.
