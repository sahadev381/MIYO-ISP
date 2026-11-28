# GenieACS runtime configuration — read by all four systemd units.
GENIEACS_MONGODB_CONNECTION_URL=mongodb://127.0.0.1:27017/genieacs
GENIEACS_EXT_DIR=/opt/genieacs/ext

# CWMP — public, CPE devices connect here
GENIEACS_CWMP_INTERFACE=0.0.0.0
GENIEACS_CWMP_PORT=7547
GENIEACS_CWMP_WORKER_PROCESSES=1

# File server — public, devices fetch firmware here
GENIEACS_FS_INTERFACE=0.0.0.0
GENIEACS_FS_PORT=7567
GENIEACS_FS_WORKER_PROCESSES=1

# NBI — localhost only; nginx publishes it on 7557 with basic auth
GENIEACS_NBI_INTERFACE=127.0.0.1
GENIEACS_NBI_PORT=17557
GENIEACS_NBI_WORKER_PROCESSES=1

# UI — localhost only; nginx publishes it on 3000 with basic auth
GENIEACS_UI_INTERFACE=127.0.0.1
GENIEACS_UI_PORT=13000
GENIEACS_UI_WORKER_PROCESSES=1
GENIEACS_UI_JWT_SECRET=@@GENIEACS_JWT@@
