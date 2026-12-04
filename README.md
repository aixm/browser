# AIXM Browser [![version](https://img.shields.io/badge/version-1.0.10-yellow.svg)](https://semver.org)
> Visualizing AIXM feature associations

AIXM Browser is a tool which evolves from [AIXM browser](https://github.com/eurocontrol-swim/aixm-graph) that aims at visualizing the various features that can be found in an [AIXM](http://aixm.aero/) 
dataset along with their associations. The representation is made via an interactive graph where the user can explore 
the features and how they connect to each other in the specific dataset. 

At this link [browser.aixm.aero](https://browser.aixm.aero/) you can have a look at a demo of 
the tool and play around with preloaded AIXM datasets or upload your AIXM XML dataset files.

## Installation

The project can get easily up and running in any machine regardless the running OS with the help of 
[Docker](https://www.docker.com/).

> Before proceeding to the next steps please make sure that you have installed on your machine:
>   - [Git](https://git-scm.com/book/en/v2/Getting-Started-Installing-Git) 
>   - [Docker](https://docs.docker.com/get-docker/)
>   - [Node.js v24](https://nodejs.org/dist/latest-v24.x/)

### Get the repository

```shell script
git clone https://github.com/aixm/browser.git
```

### Build server and client images

In the aixm-server directory:
```shell script
make create
```
In the aixm-client directory:
```shell script
make create
```

### Run the containers and install backend application

In the browser directory:
```shell script
docker compose up -d --force-recreate --build
```
In the aixm-server directory:
```shell script
make install
```

## Updating your local environment
In case a new version of the tool is available you can update your local checkout via the following steps:

### Update the git repository
In the browser directory:
```shell script
git pull --rebase origin main
```

### Stop/remove the relevant containers

In the browser directory:
```shell script
docker compose down
```

### Build updated server and client images

In the aixm-server directory:
```shell script
make create
```
In the aixm-client directory:
```shell script
make create
```

### Run the containers and update backend application

In the browser directory:
```shell script
docker compose up -d --force-recreate --build
```
In the aixm-server directory:
```shell script
make update
```

## Deploying a release

Production deployment (`browser.aixm.aero`) is automated via GitHub Actions
(`.github/workflows/deploy.yml`) — no manual rebuilding on the server.
Pushing a version tag builds and pushes all Docker images to
[GHCR](https://ghcr.io), then deploys to the droplet once a maintainer
approves it.

### Cutting a release
1. Merge your changes into `main`.
2. Tag it and push the tag:
   ```shell script
   git tag -a vX.Y.Z -m "Short description of the release"
   git push origin vX.Y.Z
   ```
3. Watch the **Actions** tab: lint → build & push `aixm-server`/`aixm-client`
   images in parallel → `deploy` (waits for approval).

### Approving a deployment
Once both build jobs succeed, the `deploy` job pauses waiting for review:
1. Open the running workflow under the **Actions** tab.
2. Click **Review deployments**, select the `production` environment.
3. **Approve and deploy** to let it proceed and SSH-deploy to the droplet,
   or **Reject** to cancel the run (the previous deployment keeps running
   untouched).

### Rolling back
If a release misbehaves, SSH to the droplet and redeploy the last
known-good tag:
```shell script
cd <deploy path>
git fetch --tags && git checkout v<previous-good-version>
make pull && make start && make migrate
```

### Backup DB data
If you want to do backup database data with day - week - month rotation, 
you should add the following job to cron on the host:
```
0 3 * * * docker exec -it aixm-postgres /usr/bin/backup.sh aixm -U aixm
```
Backups will be rotated and stored inside database container in the 
`/tmp/data/backups` folder which is mounted to host in docker compose file.

## For developers

The project is divided in two parts: [Server](./aixm-server/README.md) and [Client](./aixm-client/README.md). 

The server is the backend where the uploading and processing of the datasets happens. The api is implemented with the Laravel framework.
<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

The client is the frontend where the datasets are visualized. The interface is implemented with the Angular framework.
<p align="center"><a href="https://angular.io/" target="_blank"><img src="https://angular.io/assets/images/logos/angular/angular.svg" width="150" alt="Angular Logo"></a></p>

In order to run the project locally on your machine for development and debug reasons you need to start the server 
and the client separately.

### Server
In the aixm-server directory:
```shell script
make up
make install
```

### Client
In the aixm-client directory:
```shell script
npm install
ng serve
```

    
## Contributing
If you'd like to contribute, please fork the repository and use a feature branch. Pull requests are warmly welcome.

### Angular Linting
Linting is a crucial aspect of software development, ensuring code quality, consistency, and reliability. In the world of Angular, ESLint has become the go-to tool for enforcing coding standards and catching potential errors.

Before pushing source code to the main branch, please do the following in the aixm-client directory:
```shell script
npm run lint
```
or
```shell script
npm run lint:fix
```
### Updating libraries
The project does not use any special library except Laravel & Angular build in libraries. To keep them up to date please follow this guides:
- https://update.angular.io/
- https://laravel.com/docs/master/upgrade



## Links
- Repository: https://github.com/aixm/browser
- AIXM: http://aixm.aero/


## Licensing

See [LICENSE](LICENSE)
