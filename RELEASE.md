# Release Instructions

1. Branch: From `develop`, create a branch named `release/X.Y.Z`.
1. Version bump: Change the version in `plugin.php`.
1. Merge: Open a pull request to `develop` and merge it.
1. Trunk: Merge `develop` into `trunk` and push it (`git checkout trunk && git merge --no-ff develop && git push origin trunk`).
1. Release: Create a [new release](https://github.com/10up/wp-scrubber/releases/new) from `trunk`. Use the version number as the tag and the title, and list the changes in the body.
1. Check: Make sure the release has `wp-scrubber.zip` attached. The Release workflow builds it with the Composer dependencies.
