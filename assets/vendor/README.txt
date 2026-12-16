aetherframe browser SDK 1.0.0

The shipped JavaScript is the production build of the aetherframe browser SDK: browser.js and the
chunks it imports, from sdks/js/aetherframe/dist in the aetherframe repository. The source/
directory holds the TypeScript modules they are built from.

To adopt an SDK release, build it and run the vendoring script from the repository root:

  pnpm --filter @aetherframe/sdk build && node sdks/wordpress/vendor-sdk.mjs

The script replaces the modules and the sources, rewrites the version above, and keeps
LICENSE.txt.

Source file names end in .ts.txt to distinguish reference copies from the host application's
compilable TypeScript sources.
