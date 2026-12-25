# osTicket releases the checks run against: version and SHA-256 of its ZIP.
# Read by tests/Smoke/run.sh and tests/phpstan/osticket-source.sh.
osticket_sha256() {
    case "$1" in
        1.18) echo c0c3ef4220b8709e1dbe12503294d412390e91d638e8c6d57ab8d8403c5753e1 ;;
        1.18.5) echo f4babd1a60e83710a3e5b78ac2c53ab48b5d84ff1a0b73722a20269ede89f27b ;;
        *) echo "Unknown osTicket release '$1', add it to tests/Smoke/releases.sh" >&2; return 1 ;;
    esac
}
