// One part of the tests, chosen by PART and ONLY. See parts.sh.
import { finish } from './lib.mjs';
const { PART } = process.env;
await (await import(`./${PART}.mjs`))[PART]();
finish(`backup, ${PART} ${process.env.ONLY ?? ''}`);
