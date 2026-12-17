# Connecting Garnet's Instagram to the website

The home page shows the latest 9 posts and reels from **@garneteventspromotion**. To read them, the website needs an
access token from Meta. This is a one-time setup of about 15 minutes. Meta's menus change wording from time to
time, so the names below may differ slightly.

## 1. Make the Instagram account a professional account

In the Instagram app, signed in as @garneteventspromotion:
**Settings → Account type and tools → Switch to professional account** → choose **Business** (or Creator).
Skip this if it already shows "Professional dashboard" on the profile.

## 2. Create a Meta developer app

1. Go to **developers.facebook.com** and log in with a Facebook account (yours is fine). If asked, register as a
   developer.
2. **My Apps → Create app**.
3. For the use case, choose **"Manage messaging & content on Instagram"** (if it isn't listed, choose **Other**,
   then app type **Business**).
4. Name it, for example "Garnet website", and create it.

The app can stay in **Development** mode. It only reads Garnet's own posts, so it needs no App Review.

## 3. Add the account and generate the token

1. In the app dashboard, open **Instagram → API setup with Instagram login**.
2. Under **Generate access tokens**, click **Add account** and log in as @garneteventspromotion.
   - If Meta asks for the account to be a tester first: **App roles → Roles → Add people → Instagram Tester**,
     enter `garneteventspromotion`, then accept the invite in the Instagram app under
     **Settings → Website permissions → Apps and websites → Tester invites**. Then click Add account again.
3. Click **Generate token** next to the account, tick the box to agree, and **copy the whole token**
   (a long line of letters and numbers, usually starting with `IG`).

Treat the token like a password: don't email it or post it in chat.

## 4. Paste it on the upload page

Go to **garnetevents.in/upload**, log in, open the **Instagram** tab, paste the token and press
**Connect Instagram**. It checks the token and loads the posts straight away. "See it" opens the home page section.

## Afterwards

- **New posts** appear on the website by themselves within an hour. "Update now" on the Instagram tab fetches them
  immediately.
- **The token renews itself** every week as long as the website has visitors. If the site has no visitors for
  60 days, or the Instagram password is changed, the connection can expire. The Instagram tab then shows Instagram's
  message, and the last posts stay on the website. Generate a new token (step 3) and connect again.
- **Highlights** can't be read from Instagram by any website. Add them on the same Instagram tab: create a
  highlight, then add its photos and videos. They play like stories on the home page.
- **Disconnect** removes the posts from the website (the highlights stay).
